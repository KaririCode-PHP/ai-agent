<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use Closure;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use KaririCode\AI\Agent\Tests\Support\Process\Race;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/** Many processes do the same thing at the same moment, and one of them does it. */
#[Group('fail-closed')]
#[Group('process')]
final class RaceTest extends StoreTestCase
{
    private const int WORKERS = 20;

    #[Test]
    public function oneWorkerStoresTheRequest(): void
    {
        self::assertOneOf('Inserted', 'Replayed', Race::run(self::WORKERS, function (int $index): Closure {
            $worker = $this->worker();
            $proposed = (new Proposal(invocation: "inv-{$index}", attempt: "attempt-{$index}"))->checkpoint();

            return static fn(): string => $worker->register($proposed)->name;
        }));
    }

    #[Test]
    public function oneWorkerTakesOver(): void
    {
        $running = $this->bring($this->worker(), InvocationState::Running);
        $this->now = 130;

        self::assertOneOf('unknown', 'refused', Race::run(self::WORKERS, function () use ($running): Closure {
            $worker = $this->worker();

            return static fn(): string => $worker->takeOver($running)->state->value ?? 'refused';
        }));
        self::assertSame(2, $this->worker()->load('acme', 'inv-1')?->fence);
    }

    #[Test]
    public function oneWorkerEndsItWithEvidence(): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        $evidence = ReconciliationRecord::resolve(InvocationObservation::ReconciledSuccess, 'receipt-981');
        self::assertNotNull($evidence);

        self::assertOneOf('Saved', 'Conflict', Race::run(self::WORKERS, function () use ($unknown, $evidence): Closure {
            $worker = $this->worker();

            return static fn(): string => $worker->reconcile($unknown, $evidence)->name;
        }));
        self::assertSame(InvocationState::Succeeded, $this->worker()->load('acme', 'inv-1')?->state);
    }

    /** @param list<string> $results */
    private static function assertOneOf(string $winner, string $loser, array $results): void
    {
        sort($results);
        $expected = [$winner, ...array_fill(0, self::WORKERS - 1, $loser)];
        sort($expected);

        self::assertSame($expected, $results);
    }
}
