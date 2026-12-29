<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use DateTimeImmutable;
use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\AI\Agent\Tests\Support\TestDatabase;
use KaririCode\AI\Agent\ValueObject\InvocationLimits;
use PHPUnit\Framework\TestCase;

/** Workers of one database that share a clock. An effect may take 20 seconds, and a lease is 30 long. */
abstract class StoreTestCase extends TestCase
{
    protected int $now = 100;
    protected TestDatabase $db;

    /** @var array<string, InvocationCheckpoint> */
    private array $originals = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->db = TestDatabase::create();
        $this->originals = ['acme/inv-1' => (new Proposal())->checkpoint()];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->db->remove();
    }

    /** A worker of its own, with a session of its own. */
    final protected function worker(): DatabaseCheckpoints
    {
        return new DatabaseCheckpoints(
            writer: $this->db->open(),
            original: fn(string $tenant, string $invocation): ?InvocationCheckpoint => $this->originals["{$tenant}/{$invocation}"] ?? null,
            limits: new InvocationLimits(effectSeconds: 20, leaseSeconds: 30),
            now: fn(): DateTimeImmutable => new DateTimeImmutable('@' . $this->now),
        );
    }

    /** Stores an invocation and brings it to $state, as the worker that holds it does. */
    final protected function bring(DatabaseCheckpoints $worker, InvocationState $state, Proposal $proposal = new Proposal()): InvocationCheckpoint
    {
        $held = $proposal->checkpoint();
        $this->originals["{$proposal->tenant}/{$proposal->invocation}"] = $held;
        self::assertSame(PersistenceOutcome::Inserted, $worker->register($held));
        foreach (self::steps($state) as $fact) {
            $held = $fact === InvocationObservation::DispatchClaimed
                ? $worker->claim($held)?->running
                : $worker->commit($held, $fact);
            self::assertNotNull($held);
        }
        self::assertSame($state, $held->state);

        return $held;
    }

    /** @return iterable<string, array{InvocationState}> */
    final public static function finalStates(): iterable
    {
        foreach (InvocationState::cases() as $state) {
            if ($state->isTerminal()) {
                yield $state->value => [$state];
            }
        }
    }

    /** @return list<InvocationObservation> */
    private static function steps(InvocationState $state): array
    {
        $claimed = [InvocationObservation::AuthorizationVerified, InvocationObservation::DispatchClaimed];

        return match ($state) {
            InvocationState::Proposed => [],
            InvocationState::Authorized => [InvocationObservation::AuthorizationVerified],
            InvocationState::Denied => [InvocationObservation::AuthorizationDenied],
            InvocationState::CancelledLocal => [InvocationObservation::DispatchProvenAbsent],
            InvocationState::Running => $claimed,
            InvocationState::Succeeded => [...$claimed, InvocationObservation::CompletionVerified],
            InvocationState::Failed => [...$claimed, InvocationObservation::FailureCertain],
            InvocationState::CancelledRemote => [...$claimed, InvocationObservation::RemoteCancellationConfirmed],
            InvocationState::Unknown => [...$claimed, InvocationObservation::OutcomeUncertain],
        };
    }
}
