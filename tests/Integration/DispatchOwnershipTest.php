<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Integration\Database\DatabaseLease;
use KaririCode\AI\Agent\Integration\Database\DatabaseOutboxClaim;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Persistence\CheckpointRecord;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\CheckpointFixture;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\CheckpointProcessRace;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofConnection;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Who may say how a dispatch ended: ADR-002, "Who may say what". */
final class DispatchOwnershipTest extends TestCase
{
    private int $now = 100;
    private ProofConnection $db;
    private CheckpointFixture $fixture;
    private InvocationCheckpoint $initial;

    protected function setUp(): void
    {
        $this->fixture = new CheckpointFixture();
        $this->initial = $this->fixture->record();
        $this->database();
    }

    protected function tearDown(): void
    {
        $this->db->remove();
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('ends')]
    public function aWorkerThatTookOverCannotSayHowTheDispatchEnded(InvocationObservation $end): void
    {
        $running = $this->running('worker-1');
        self::assertTrue($this->claim($running, 'worker-1'));
        $taken = $this->takeOver($running, 'worker-2');

        self::assertNotSame(PersistenceOutcome::Saved, $this->commit($taken, $end, 'worker-2'));
        self::assertSame(PersistenceOutcome::Saved, $this->commit($taken, InvocationObservation::OutcomeUncertain, 'worker-2'));
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('ends')]
    public function onlyTheClaimantSaysHowItEndedEvenAfterItsLease(InvocationObservation $end): void
    {
        $running = $this->running('worker-1');
        self::assertTrue($this->claim($running, 'worker-1'));
        $this->now = 500;

        self::assertNotSame(PersistenceOutcome::Saved, $this->commit($running, $end, 'worker-2'));
        self::assertSame(PersistenceOutcome::Saved, $this->commit($running, $end, 'worker-1'));
    }

    /** @return iterable<string, array{InvocationObservation}> */
    public static function ends(): iterable
    {
        yield 'succeeded' => [InvocationObservation::CompletionVerified];
        yield 'failed' => [InvocationObservation::FailureCertain];
        yield 'not sent' => [InvocationObservation::DispatchProvenAbsent];
        yield 'cancelled by the provider' => [InvocationObservation::RemoteCancellationConfirmed];
    }

    #[Test]
    #[Group('fail-closed')]
    public function aDispatchThatNobodyClaimedDidNotHappen(): void
    {
        $running = $this->running('worker-1');

        self::assertNotSame(PersistenceOutcome::Saved, $this->commit($running, InvocationObservation::CompletionVerified, 'worker-1'));
        self::assertNotSame(PersistenceOutcome::Saved, $this->commit($running, InvocationObservation::FailureCertain, 'worker-1'));
        self::assertSame(PersistenceOutcome::Saved, $this->commit($running, InvocationObservation::DispatchProvenAbsent, 'worker-1'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function anEffectThatMayRunIsNeverRecordedAsNotSent(): void
    {
        for ($round = 0; $round < 12; ++$round) {
            $this->db->remove();
            $this->database();
            $this->now = 100;
            $running = $this->running('worker-1');
            $this->now = 110;   // the lease of worker 1 is over for worker 2, whose clock is ahead

            $results = (new CheckpointProcessRace())->run(2, function (int $index) use ($running): ProofOutcome {
                if ($index === 0) {
                    $this->now = 109;

                    return $this->claim($running, 'worker-1') ? ProofOutcome::Delivered : ProofOutcome::Denied;
                }
                $taken = $this->lease('worker-2')->takeOver($this->db->open(), $running);
                $next = new CheckpointRecord($running->checkpoint, $running->fenceToken + 1);

                return $taken === PersistenceOutcome::Saved && $this->commit($next, InvocationObservation::DispatchProvenAbsent, 'worker-2') === PersistenceOutcome::Saved
                    ? ProofOutcome::Saved
                    : ProofOutcome::Conflict;
            });

            self::assertNotSame(['Delivered', 'Saved'], $results, 'round ' . $round);
        }
    }

    private function database(): void
    {
        $this->db = ProofConnection::sqlite();
        $this->db->open()->executeStatement((string) file_get_contents(__DIR__ . '/../../resources/database/agent.sql'));
    }

    private function running(string $worker): CheckpointRecord
    {
        $store = $this->store($worker);
        $authorized = $this->fixture->transition($this->initial, InvocationObservation::AuthorizationVerified);
        $running = $this->fixture->transition($authorized, InvocationObservation::DispatchIntentCommitted);
        self::assertSame(PersistenceOutcome::Inserted, $store->register($this->initial, 1));
        self::assertSame(PersistenceOutcome::Saved, $store->commitTransition(new CheckpointRecord($authorized, 1), $this->initial->revision));
        self::assertSame(PersistenceOutcome::Saved, $store->commitTransition(new CheckpointRecord($running, 1), $authorized->revision));

        return new CheckpointRecord($running, 1);
    }

    private function claim(CheckpointRecord $running, string $worker): bool
    {
        return (new DatabaseOutboxClaim($this->db->open(), $running, $this->lease($worker)))
            ->claim($running->checkpoint->binding, $running->checkpoint->identity->attemptId);
    }

    private function takeOver(CheckpointRecord $running, string $worker): CheckpointRecord
    {
        $this->now = 500;
        self::assertSame(PersistenceOutcome::Saved, $this->lease($worker)->takeOver($this->db->open(), $running));

        return new CheckpointRecord($running->checkpoint, $running->fenceToken + 1);
    }

    private function commit(CheckpointRecord $from, InvocationObservation $fact, string $worker): PersistenceOutcome
    {
        return $this->store($worker)->commitTransition(
            new CheckpointRecord($this->fixture->transition($from->checkpoint, $fact), $from->fenceToken),
            $from->checkpoint->revision,
        );
    }

    private function store(string $worker): DatabaseCheckpoints
    {
        return new DatabaseCheckpoints(writer: $this->db->open(), original: fn(): InvocationCheckpoint => $this->initial, lease: $this->lease($worker));
    }

    private function lease(string $worker): DatabaseLease
    {
        $lease = DatabaseLease::forWorker(worker: $worker, seconds: 10, clock: fn(): int => $this->now);
        self::assertNotNull($lease);

        return $lease;
    }
}
