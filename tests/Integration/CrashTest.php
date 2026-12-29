<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use DateTimeImmutable;
use KaririCode\AI\Agent\Core\InvocationExecutor;
use KaririCode\AI\Agent\Enum\ExecutionReason;
use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Tests\Support\AfterStatement;
use KaririCode\AI\Agent\Tests\Support\CallbackPolicy;
use KaririCode\AI\Agent\Tests\Support\Process\Child;
use KaririCode\AI\Agent\Tests\Support\Process\Race;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\AI\Agent\Tests\Support\Provider;
use KaririCode\AI\Agent\ValueObject\EffectOutcome;
use KaririCode\AI\Agent\ValueObject\ExecutionResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Processes die with SIGKILL, and others go on: INVOCATION_LIFECYCLE.md, "After a crash" and "Recovery". */
#[Group('fail-closed')]
#[Group('process')]
final class CrashTest extends StoreTestCase
{
    private Provider $provider;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new Provider();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->provider->close();
        parent::tearDown();
    }

    /**
     * A process dies at $point of execute(). Another one recovers what it left and dies too, after its first statement,
     * then after its second one, and so on until it comes to its end. A third one recovers what is left then, and the
     * person sends the request again.
     */
    #[Test]
    #[DataProvider('deaths')]
    public function theRecordEndsWithTheTruthAndNothingIsPaidTwice(int|string $point, ?InvocationState $stored, int $paid, ?InvocationState $end): void
    {
        $round = 0;
        $answer = '';
        while ($answer === '' && $round < 20) {
            ++$round;
            $first = Proposal::number($round);
            $this->now = 100;
            Child::run(fn(): ExecutionResult => $this->pay($first, $point))->wait();
            self::assertSame($stored, $this->state($first));

            $this->now = 130;
            [$answer] = Race::run(1, fn(): \Closure => fn(): string => 'took ' . $this->executor(new AfterStatement($round, Child::die(...)))->recover(10));
            $state = $this->state($first);
            self::assertSame($stored === InvocationState::Running && $state?->isTerminal() === true ? 1 : 0, $this->evidence($first), "an end and its evidence, round {$round}");

            $this->now = 160;
            $this->executor()->recover(10);
            self::assertSame([$end, $paid], [$this->state($first), $this->payments($round)], "round {$round}");

            $again = $this->pay(new Proposal(invocation: "again-{$round}", key: $first->key, attempt: "again-{$round}"));
            self::assertSame($end === null ? [ExecutionReason::EffectRan, InvocationState::Succeeded] : [ExecutionReason::Repeated, $end], [$again->reason, $again->state]);
            self::assertSame($end === null ? 1 : $paid, $this->payments($round), "sent again, round {$round}");
        }
        self::assertGreaterThan(1, $round, 'The second process never died.');
        self::assertNotSame('', $answer, 'The second process never came to its end.');
    }

    /** @return iterable<string, array{int|string, ?InvocationState, int, ?InvocationState}> where it dies, what is stored then, the payments, and the end */
    public static function deaths(): iterable
    {
        yield 'before it stored the request' => ['at once', null, 0, null];
        yield 'after the request' => [1, InvocationState::Proposed, 0, InvocationState::CancelledLocal];
        yield 'after the approval' => [2, InvocationState::Authorized, 0, InvocationState::CancelledLocal];
        yield 'after the claim' => [3, InvocationState::Running, 0, InvocationState::Failed];
        yield 'in the effect, before the payment' => ['before the payment', InvocationState::Running, 0, InvocationState::Failed];
        yield 'in the effect, after the payment' => ['after the payment', InvocationState::Running, 1, InvocationState::Succeeded];
        yield 'after the end' => [4, InvocationState::Succeeded, 1, InvocationState::Succeeded];
    }

    #[Test]
    public function manyWorkersRecoverEachInvocationOnce(): void
    {
        for ($number = 1; $number <= 24; ++$number) {
            $this->bring($this->worker(), InvocationState::Running, Proposal::number($number));
        }
        $this->now = 130;
        $taken = Race::run(8, function (): \Closure {
            $executor = $this->executor();

            return static fn(): string => (string) $executor->recover(100);
        });
        $asked = $this->provider->questions();

        self::assertSame(24, array_sum(array_map(intval(...), $taken)));
        self::assertCount(24, $asked);
        self::assertSame($asked, array_unique($asked));
    }

    /** @param int|string $dies the number of its last statement, or the place where it dies */
    private function pay(Proposal $proposal, int|string $dies = 'never'): ExecutionResult
    {
        $here = static fn(string $place): mixed => $place === $dies ? Child::die() : null;
        $here('at once');

        return $this->executor(\is_int($dies) ? new AfterStatement($dies, Child::die(...)) : null)->execute(
            $proposal->context(),
            $proposal->proposal(),
            function () use ($proposal, $here): EffectOutcome {
                $here('before the payment');
                $receipt = $this->provider->pay($proposal->attempt);
                $here('after the payment');

                return EffectOutcome::succeeded(null, $receipt);
            },
        );
    }

    private function executor(?EventDispatcherInterface $listener = null): InvocationExecutor
    {
        return new InvocationExecutor(
            store: $this->worker($listener),
            policy: new CallbackPolicy(static fn(): bool => true),
            authority: $this->provider,
            now: fn(): DateTimeImmutable => ($this->clock)(),
        );
    }

    private function state(Proposal $proposal): ?InvocationState
    {
        return $this->worker()->load($proposal->tenant, $proposal->invocation)?->state;
    }

    private function evidence(Proposal $proposal): int
    {
        $count = $this->db->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_agent_evidence WHERE invocation_key = ?', [hash('sha256', $proposal->invocation)])->fetchOne();
        self::assertIsInt($count);

        return $count;
    }

    /** The payments of the first process of a round and of the one that sent the request again. */
    private function payments(int $round): int
    {
        return \count(array_intersect($this->provider->payments(), ["attempt-{$round}", "again-{$round}"]));
    }
}
