<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\PreDispatchDecision;
use KaririCode\AI\Agent\Invocation\PreDispatchGate;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Tests\Support\CallbackPolicy;
use KaririCode\AI\Agent\Tests\Support\Process\Race;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/** Who may say how a dispatch ended: ADR-002, "Who may say what". */
final class DispatchOwnershipTest extends StoreTestCase
{
    #[Test]
    #[Group('fail-closed')]
    public function theGateLetsAnEffectRunOnce(): void
    {
        $worker = $this->worker();
        $authorized = $this->bring($worker, InvocationState::Authorized);
        $now = fn(): DateTimeImmutable => new DateTimeImmutable('@' . $this->now);
        $gate = new PreDispatchGate(policy: new CallbackPolicy(static fn(): bool => true), store: $worker, now: $now);
        $recheck = (new Proposal())->recheck($now);

        self::assertSame(PreDispatchDecision::Authorized, $gate->authorize($authorized, $recheck));
        self::assertSame(PreDispatchDecision::NotClaimed, $gate->authorize($authorized, $recheck));
        self::assertSame(InvocationState::Running, $worker->load('acme', 'inv-1')?->state);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('ends')]
    public function aWorkerThatTookOverCannotSayHowTheDispatchEnded(InvocationObservation $end): void
    {
        $running = $this->bring($this->worker(), InvocationState::Running);
        $this->now = 130;
        $worker = $this->worker();
        $unknown = $worker->takeOver($running);

        self::assertNotNull($unknown);
        self::assertNull($worker->commit($running, $end));
        self::assertNull($worker->commit($unknown, $end));
        self::assertSame(InvocationState::Unknown, $worker->load('acme', 'inv-1')?->state);
    }

    #[Test]
    #[DataProvider('ends')]
    public function theClaimantSaysHowItEndedAlsoAfterItsLease(InvocationObservation $end): void
    {
        $claimant = $this->worker();
        $running = $this->bring($claimant, InvocationState::Running);
        $this->now = 500;

        self::assertNull($this->worker()->commit($running, $end));
        self::assertTrue($claimant->commit($running, $end)?->state->isTerminal());
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('ends')]
    public function aClaimantThatLostTheDispatchWritesNothing(InvocationObservation $end): void
    {
        $claimant = $this->worker();
        $running = $this->bring($claimant, InvocationState::Running);
        $this->now = 130;
        self::assertNotNull($this->worker()->takeOver($running));

        self::assertNull($claimant->commit($running, $end));
        self::assertSame(InvocationState::Unknown, $claimant->load('acme', 'inv-1')?->state);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('ends')]
    public function aDispatchThatNobodyClaimedHasNoEndOfAnEffect(InvocationObservation $end): void
    {
        $worker = $this->worker();
        $authorized = $this->bring($worker, InvocationState::Authorized);
        $next = $worker->commit($authorized, $end);

        self::assertSame($end === InvocationObservation::DispatchProvenAbsent ? InvocationState::CancelledLocal : null, $next?->state);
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
    #[Group('process')]
    public function anEffectThatMayRunIsNeverRecordedAsNotSent(): void
    {
        for ($round = 0; $round < 12; ++$round) {
            $this->db->remove();
            $this->setUp();
            $results = Race::run(2, function (int $index) use ($round): \Closure {
                $worker = $this->worker();
                if ($index === 0) {
                    $authorized = $this->bring($worker, InvocationState::Authorized);
                    $this->now = 129;

                    return static fn(): string => $worker->claim($authorized) === null ? 'refused' : 'claimed';
                }
                $this->now = 130;

                return static function () use ($worker, $round): string {
                    usleep(200 * $round);   // a little later in each round, so that both workers come first sometimes
                    $left = $worker->load('acme', 'inv-1');

                    return ($left === null ? null : $worker->takeOver($left))->state->value ?? 'refused';
                };
            });

            self::assertContains($results, [['claimed', 'refused'], ['refused', 'cancelled_local']], "round {$round}");
        }
    }
}
