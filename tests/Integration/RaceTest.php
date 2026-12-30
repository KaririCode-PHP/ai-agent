<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use Closure;
use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Tests\Support\Process\Race;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;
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
        $this->bring($this->worker(), InvocationState::Running);
        $this->now = 130;

        self::assertOneOf('unknown', 'nothing left', Race::run(self::WORKERS, function (): Closure {
            $worker = $this->worker();

            return static fn(): string => $worker->takeOver()->state->value ?? 'nothing left';
        }));
        self::assertSame(2, $this->worker()->load('acme', 'inv-1')?->fence);
    }

    #[Test]
    public function eachWorkerTakesAnInvocationOfItsOwn(): void
    {
        $left = [];
        for ($number = 0; $number < self::WORKERS; ++$number) {
            $left[] = $this->bring($this->worker(), InvocationState::Running, Proposal::number($number))->identity->invocationId;
        }
        $this->now = 130;
        $taken = Race::run(self::WORKERS, function (): Closure {
            $worker = $this->worker();

            return static fn(): string => $worker->takeOver()->identity->invocationId ?? 'nothing left';
        });
        sort($left);
        sort($taken);

        self::assertSame($left, $taken);
    }

    #[Test]
    public function onePieceOfEvidenceEndsItAndTheOthersAreKept(): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        $results = Race::run(self::WORKERS, function (int $index) use ($unknown): Closure {
            $worker = $this->worker();
            $evidence = $index % 2 === 0 ? ReconciliationRecord::happened("receipt-{$index}") : ReconciliationRecord::didNotHappen("receipt-{$index}");
            self::assertNotNull($evidence);

            return static fn(): string => $worker->reconcile($unknown, $evidence)->name;
        });
        sort($results);

        // Half of them say the same as the first one, and half of them the opposite.
        $half = intdiv(self::WORKERS, 2);
        self::assertSame([...array_fill(0, $half, 'Conflict'), ...array_fill(0, $half - 1, 'Replayed'), 'Saved'], $results);
        self::assertSame($unknown->revision + 1, $this->worker()->load('acme', 'inv-1')?->revision);
        self::assertEquals(self::WORKERS, $this->db->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_agent_evidence')->fetchOne());
    }

    #[Test]
    public function oneReferenceProvesOneInvocation(): void
    {
        $unknown = [];
        for ($index = 0; $index < self::WORKERS; ++$index) {
            $unknown[] = $this->bring($this->worker(), InvocationState::Unknown, Proposal::number($index));
        }

        self::assertOneOf('Saved', 'Denied', Race::run(self::WORKERS, function (int $index) use ($unknown): Closure {
            $worker = $this->worker();
            $evidence = ReconciliationRecord::happened('receipt-981');
            self::assertNotNull($evidence);

            return static fn(): string => $worker->reconcile($unknown[$index], $evidence)->name;
        }));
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
