<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Contract\ReconciliationAuthority;
use KaririCode\AI\Agent\Core\InvocationExecutor;
use KaririCode\AI\Agent\Enum\Disruption;
use KaririCode\AI\Agent\Enum\ExecutionReason;
use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\Exception\OpenTransactionException;
use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Tests\Support\AfterStatement;
use KaririCode\AI\Agent\Tests\Support\CallbackPolicy;
use KaririCode\AI\Agent\Tests\Support\Process\Race;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\AI\Agent\Tests\Support\Provider;
use KaririCode\AI\Agent\Tests\Support\SyntheticContext;
use KaririCode\AI\Agent\Tests\Support\SyntheticIdentity;
use KaririCode\AI\Agent\Tests\Support\TestDatabase;
use KaririCode\AI\Agent\ValueObject\EffectOutcome;
use KaririCode\AI\Agent\ValueObject\ExecutionResult;
use KaririCode\AI\Agent\ValueObject\InvocationProposal;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/** What execute() makes of a request: INVOCATION_LIFECYCLE.md, from "Before the effect" to "A request that comes again". */
final class ExecutionTest extends StoreTestCase
{
    private ContextStorage $context;
    private CallbackPolicy $policy;

    /** @var list<array<string, mixed>> the arguments of each payment */
    private array $payments = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->context = (new Proposal())->context();
        $this->policy = new CallbackPolicy(static fn(): bool => true);
    }

    #[Test]
    public function theEffectRunsAndItsEndIsStored(): void
    {
        self::assertEquals(
            new ExecutionResult(reason: ExecutionReason::EffectRan, state: InvocationState::Succeeded, stored: true, result: 'Thank you.', reference: 'receipt-981'),
            $this->execute(),
        );
        self::assertSame([['invoice' => '42']], $this->payments);
        $stored = $this->worker()->load('acme', 'inv-1');
        self::assertSame([InvocationState::Succeeded, 'receipt-981'], [$stored?->state, $stored?->reference]);
    }

    #[Test]
    public function theEffectRunsWhenItsClaimIsStoredAndKnowsItsDeadline(): void
    {
        $seen = [];
        $this->execute(effect: function (array $arguments, DateTimeImmutable $deadline) use (&$seen): EffectOutcome {
            $seen = [$this->state('inv-1'), $deadline->getTimestamp()];

            return EffectOutcome::unknown();
        });

        self::assertSame([InvocationState::Running, 120], $seen);
    }

    /** The clock of Berlin shows ten seconds before three, and then it goes back to two. */
    #[Test]
    public function aNightWithAnHourMoreMakesNoDeadlineAndNoLeaseLonger(): void
    {
        $at = 1_792_889_990;
        $this->clock = static fn(): DateTimeImmutable => (new DateTimeImmutable("@{$at}"))->setTimezone(new \DateTimeZone('Europe/Berlin'));
        $seen = [];
        $this->execute(new Proposal(expiresAt: $at + 300), function (array $arguments, DateTimeImmutable $deadline) use (&$seen): EffectOutcome {
            $seen = [$deadline->getTimestamp(), $this->db->open()->executeQuery('SELECT lease_until FROM kc_ai_agent_checkpoint')->fetchOne()];

            return EffectOutcome::unknown();
        });

        self::assertEquals([$at + 20, ($at + 30) * 1_000_000], $seen);
    }

    #[Test]
    public function thePolicyJudgesThePersonAndTheArgumentsTwice(): void
    {
        $asked = [];
        $this->policy = new CallbackPolicy(static function (Identity $person, InvocationProposal $proposal) use (&$asked): bool {
            $asked[] = [$person->subject, $proposal->target->action, $proposal->arguments];

            return true;
        });
        $this->execute();

        self::assertSame(array_fill(0, 2, ['ana', 'invoice.pay', ['invoice' => '42']]), $asked);
    }

    #[Test]
    #[Group('fail-closed')]
    public function theEffectGetsWhatWasApprovedWhateverChangesMeanwhile(): void
    {
        $cents = 9_900;
        $approved = (new Proposal(arguments: ['invoice' => '42', 'cents' => &$cents]))->proposal();
        $this->policy = new CallbackPolicy(static function () use (&$cents): bool {
            $cents = 1_000_000;

            return true;
        });
        $this->executor()->execute($this->context, $approved, $this->pay(...));

        self::assertSame(1_000_000, $cents);
        self::assertSame([['invoice' => '42', 'cents' => 9_900]], $this->payments);
    }

    /** @param Closure(self): void $change */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('changes')]
    public function aChangeAtAnyMomentBeforeTheEffectPreventsIt(Closure $change, ExecutionReason $reason): void
    {
        foreach (self::moments() as $number => [$when, $statement, $question]) {
            [$this->now, $this->context] = [100, (new Proposal())->context()];
            $result = $this->executeWhile(proposal: Proposal::number($number), statement: $statement, question: $question, happens: fn() => $change($this));

            self::assertEquals(new ExecutionResult(reason: $reason, state: InvocationState::CancelledLocal, stored: true), $result, $when);
            self::assertSame(InvocationState::CancelledLocal, $this->state("inv-{$number}"), $when);
        }
        self::assertSame([], $this->payments);
    }

    /** @return iterable<string, array{Closure(self): void, ExecutionReason}> */
    public static function changes(): iterable
    {
        yield 'another person' => [static function (self $test): void {
            $test->context->store(Identity::class, new SyntheticIdentity('eve', 'acme'));
        }, ExecutionReason::ContextChanged];
        yield 'another tenant' => [static function (self $test): void {
            $test->context->store(Identity::class, new SyntheticIdentity('ana', 'globex'));
        }, ExecutionReason::ContextChanged];
        yield 'nobody' => [static function (self $test): void {
            $test->context->clear();
        }, ExecutionReason::ContextChanged];
        yield 'too late' => [static function (self $test): void {
            $test->now = 1_000;
        }, ExecutionReason::Expired];
    }

    /** @return list<array{string, int, int}> when it is, the statement that has just run, and the question that the policy answers */
    private static function moments(): array
    {
        return [
            ['after the request was stored', 1, 0],
            ['while the policy decides', 0, 1],
            ['after the approval was stored', 2, 0],
            ['after the claim', 3, 0],
            ['while the policy decides again', 0, 2],
        ];
    }

    #[Test]
    #[Group('fail-closed')]
    public function aClaimThatTookTheTimeOfTheEffectPreventsIt(): void
    {
        foreach ([[119, ExecutionReason::EffectRan], [120, ExecutionReason::Expired]] as [$second, $reason]) {
            $this->now = 100;
            $result = $this->executeWhile(proposal: Proposal::number($second), statement: 3, question: 0, happens: function () use ($second): void {
                $this->now = $second;
            });

            self::assertSame($reason, $result->reason);
        }
        self::assertCount(1, $this->payments);
        self::assertSame(InvocationState::CancelledLocal, $this->state('inv-120'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRightThatIsTakenAwayDuringTheClaimPreventsTheEffect(): void
    {
        $isAllowed = true;
        $this->policy = new CallbackPolicy(static function () use (&$isAllowed): bool {
            return $isAllowed;
        });
        $result = $this->execute(worker: $this->worker(new AfterStatement(3, static function () use (&$isAllowed): void {
            $isAllowed = false;
        })));

        self::assertEquals(new ExecutionResult(reason: ExecutionReason::PolicyRefused, state: InvocationState::Denied, stored: true), $result);
        self::assertSame([InvocationState::Denied, []], [$this->state('inv-1'), $this->payments]);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('questions')]
    public function aRefusalOfThePolicyIsFinal(int $question): void
    {
        $this->policy = new CallbackPolicy(fn(): bool => $this->policy->calls !== $question);

        self::assertEquals(new ExecutionResult(reason: ExecutionReason::PolicyRefused, state: InvocationState::Denied, stored: true), $this->execute());
        self::assertSame($question, $this->policy->calls);
        self::assertEquals(new ExecutionResult(reason: ExecutionReason::Repeated, state: InvocationState::Denied, stored: true), $this->execute());
        self::assertSame([], $this->payments);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRequestThatWasDeniedKeepsItsKey(): void
    {
        $this->policy = new CallbackPolicy(static fn(Identity $person): bool => $person->subject === 'bia');
        self::assertSame(ExecutionReason::PolicyRefused, $this->execute()->reason);

        $this->context = (new Proposal(person: 'bia'))->context();
        self::assertEquals(new ExecutionResult(ExecutionReason::Conflict), $this->execute(new Proposal(invocation: 'inv-2', attempt: 'attempt-2', person: 'bia')));
        self::assertSame([], $this->payments);
        self::assertSame(ExecutionReason::EffectRan, $this->execute(new Proposal(invocation: 'inv-3', key: 'invoice-42-42-42-42-2', attempt: 'attempt-3', person: 'bia'))->reason);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('questions')]
    public function aPolicyThatFailsRefuses(int $question): void
    {
        $this->policy = new CallbackPolicy(fn(): bool => $this->policy->calls === $question ? throw new \RuntimeException('The policy server is down.') : true);

        self::assertEquals(new ExecutionResult(reason: ExecutionReason::Unavailable, state: InvocationState::CancelledLocal, stored: true, failure: new \RuntimeException('The policy server is down.')), $this->execute());
        self::assertSame([InvocationState::CancelledLocal, []], [$this->state('inv-1'), $this->payments]);
        $this->assertReported(Disruption::CheckFailed, \RuntimeException::class);
    }

    /** @return iterable<string, array{int}> */
    public static function questions(): iterable
    {
        yield 'the first time' => [1];
        yield 'just before the effect' => [2];
    }

    #[Test]
    #[Group('fail-closed')]
    public function aClockThatGoesBackDoesNotReviveARequest(): void
    {
        $this->now = 1_000;
        self::assertSame(ExecutionReason::Expired, $this->execute()->reason);
        $this->now = 100;

        self::assertEquals(new ExecutionResult(reason: ExecutionReason::Repeated, state: InvocationState::CancelledLocal, stored: true), $this->execute());
        self::assertSame([], $this->payments);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('readsOfTheClock')]
    public function aClockThatFailsPreventsTheEffect(int $read, InvocationState $reached): void
    {
        $works = $this->clock;
        $this->clock = self::failing($works, $read, $read);
        self::assertEquals(new ExecutionResult(reason: ExecutionReason::Unavailable, state: InvocationState::CancelledLocal, stored: true, failure: new \RuntimeException('The clock is not there.')), $this->execute(Proposal::number(1)));
        $this->assertReported(Disruption::CheckFailed, \RuntimeException::class);
        self::assertSame(InvocationState::CancelledLocal, $this->state('inv-1'));

        // It stays away, so nothing can be stored any more. Recovery ends the invocation.
        $this->clock = self::failing($works, $read, \PHP_INT_MAX);
        self::assertEquals(new ExecutionResult(reason: ExecutionReason::Unavailable, state: InvocationState::CancelledLocal, failure: new \RuntimeException('The clock is not there.')), $this->execute(Proposal::number(2)));
        $this->assertReported(Disruption::CheckFailed, \RuntimeException::class, 'inv-2');
        $this->assertReported(Disruption::CheckFailed, \RuntimeException::class, 'inv-2');   // the refusal is not stored
        self::assertSame([$reached, []], [$this->state('inv-2'), $this->payments]);
    }

    /** @return iterable<string, array{int, InvocationState}> */
    public static function readsOfTheClock(): iterable
    {
        yield 'before the policy decides' => [2, InvocationState::Proposed];
        yield 'after the policy decided' => [3, InvocationState::Proposed];
        yield 'when the approval is stored' => [4, InvocationState::Proposed];
        yield 'when the dispatch is claimed' => [5, InvocationState::Authorized];
        yield 'before the policy decides again' => [6, InvocationState::Running];
        yield 'after the policy decided again' => [7, InvocationState::Running];
        yield 'when the deadline is compared' => [8, InvocationState::Running];
    }

    /**
     * @param Closure(): DateTimeImmutable $clock
     *
     * @return Closure(): DateTimeImmutable a clock that fails from one read to another one
     */
    private static function failing(Closure $clock, int $from, int $to): Closure
    {
        $read = 0;

        return static function () use ($clock, $from, $to, &$read): DateTimeImmutable {
            ++$read;

            return $read >= $from && $read <= $to ? throw new \RuntimeException('The clock is not there.') : $clock();
        };
    }

    /** After a statement whose answer was lost nobody knows whether it was stored. Here it was. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('lostAnswers')]
    public function aWriteWhoseAnswerIsLostPreventsTheEffect(int $statement): void
    {
        $result = $this->execute(worker: $this->worker(new AfterStatement($statement, self::connectionLost(...))));

        self::assertEquals(new ExecutionResult(reason: ExecutionReason::Unavailable, state: InvocationState::CancelledLocal, stored: true, failure: new \RuntimeException('The connection is gone.')), $result);
        self::assertSame([InvocationState::CancelledLocal, []], [$this->state('inv-1'), $this->payments]);
        $this->assertReported(Disruption::CheckFailed, \RuntimeException::class);
    }

    /** @return iterable<string, array{int}> */
    public static function lostAnswers(): iterable
    {
        yield 'of the approval' => [2];
        yield 'of the claim' => [3];
    }

    #[Test]
    #[Group('fail-closed')]
    public function nobodyKnowsTheStateOfARequestThatTheStoreDidNotConfirm(): void
    {
        self::assertEquals(new ExecutionResult(ExecutionReason::Unavailable, failure: new \RuntimeException('The connection is gone.')), $this->execute(worker: $this->worker(new AfterStatement(1, self::connectionLost(...)))));
        $this->assertReported(Disruption::CheckFailed, \RuntimeException::class);
        self::assertSame([InvocationState::Proposed, []], [$this->state('inv-1'), $this->payments]);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aStoreThatStaysAwayPreventsTheEffect(): void
    {
        $admin = $this->db->open();
        foreach ([[0, null, null], [1, InvocationState::CancelledLocal, InvocationState::Proposed], [2, InvocationState::CancelledLocal, InvocationState::Authorized]] as [$statement, $state, $left]) {
            $goes = static fn() => $admin->executeStatement('ALTER TABLE kc_ai_agent_checkpoint RENAME TO away');
            $worker = $this->worker(new AfterStatement($statement, $goes));
            if ($statement === 0) {
                $goes();
            }
            $result = $this->execute(Proposal::number($statement), worker: $worker);
            $admin->executeStatement('ALTER TABLE away RENAME TO kc_ai_agent_checkpoint');

            self::assertSame([ExecutionReason::Unavailable, $state, false], [$result->reason, $result->state, $result->stored]);
            self::assertInstanceOf(QueryException::class, $result->failure);
            self::assertSame($left, $this->state("inv-{$statement}"));
            $this->assertReported(Disruption::CheckFailed, QueryException::class, "inv-{$statement}");
            if ($state !== null) {
                $this->assertReported(Disruption::CheckFailed, QueryException::class, "inv-{$statement}");   // the refusal is not stored
            }
        }
        self::assertSame([], $this->payments);
    }

    private static function connectionLost(): never
    {
        throw new \RuntimeException('The connection is gone.');
    }

    /** Recovery ends what this worker held for too long. After the claim it cannot know that nothing ran. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('delays')]
    public function aWorkerThatWasTooSlowRunsNothing(int $statement, int $question, ExecutionReason $reason, InvocationState $stored): void
    {
        $result = $this->executeWhile(proposal: new Proposal(), statement: $statement, question: $question, happens: $this->takeOver(...));

        self::assertEquals(new ExecutionResult(reason: $reason, state: InvocationState::CancelledLocal), $result);
        self::assertSame([$stored, []], [$this->state('inv-1'), $this->payments]);
    }

    /** @return iterable<string, array{int, int, ExecutionReason, InvocationState}> */
    public static function delays(): iterable
    {
        yield 'while the policy decides' => [0, 1, ExecutionReason::TakenOver, InvocationState::CancelledLocal];
        yield 'after the approval was stored' => [2, 0, ExecutionReason::TakenOver, InvocationState::CancelledLocal];
        yield 'while the policy decides again' => [0, 2, ExecutionReason::Expired, InvocationState::Unknown];
    }

    private function takeOver(): void
    {
        $this->now = 130;
        self::assertNotNull($this->worker()->takeOver());
    }

    /**
     * @param Closure(): EffectOutcome $effect
     * @param ?class-string<\Throwable> $failureClass
     */
    #[Test]
    #[DataProvider('outcomes')]
    public function theEndIsWhatTheEffectSaysOrUnknown(Closure $effect, ExecutionResult $expected, ?string $failureClass = null): void
    {
        $result = $this->execute(effect: $effect);
        $stored = $this->worker()->load('acme', 'inv-1');

        self::assertEquals($expected, new ExecutionResult(reason: $result->reason, state: $result->state, stored: $result->stored, result: $result->result, reference: $result->reference));
        self::assertSame([$expected->state, $expected->reference], [$stored?->state, $stored?->reference]);
        self::assertSame($failureClass, $result->failure === null ? null : $result->failure::class);
        if ($failureClass !== null) {
            $this->assertReported(Disruption::EffectFailed, $failureClass);
        }
    }

    /** @return iterable<string, array{0: Closure, 1: ExecutionResult, 2?: class-string<\Throwable>}> */
    public static function outcomes(): iterable
    {
        $ran = static fn(InvocationState $state, mixed $result = null, ?string $reference = null): ExecutionResult
            => new ExecutionResult(reason: ExecutionReason::EffectRan, state: $state, stored: true, result: $result, reference: $reference);

        yield 'it did not happen' => [static fn(): EffectOutcome => EffectOutcome::failed('Declined.', 'decline-7'), $ran(InvocationState::Failed, 'Declined.', 'decline-7')];
        yield 'the provider cancelled it' => [static fn(): EffectOutcome => EffectOutcome::cancelled(), $ran(InvocationState::CancelledRemote)];
        yield 'nobody knows' => [static fn(): EffectOutcome => EffectOutcome::unknown(), $ran(InvocationState::Unknown)];
        yield 'it throws' => [static fn(): EffectOutcome => throw new \RuntimeException('The provider did not answer.'), $ran(InvocationState::Unknown), \RuntimeException::class];
        yield 'it returns something else' => [static fn(): string => 'paid', $ran(InvocationState::Unknown), \TypeError::class];
        yield 'its reference has another form' => [static fn(): EffectOutcome => EffectOutcome::succeeded('Thank you.', "receipt\n981"), $ran(InvocationState::Succeeded, 'Thank you.')];
    }

    #[Test]
    #[DataProvider('lateOutcomes')]
    public function onlyASuccessCountsAfterTheDeadline(EffectOutcome $says, InvocationState $state): void
    {
        foreach ([119, 120] as $second) {
            $this->now = 100;
            $result = $this->execute(Proposal::number($second), function () use ($says, $second): EffectOutcome {
                $this->now = $second;

                return $says;
            });
            $isLate = $second === 120;

            self::assertSame([$isLate ? $state : $says->state, true, 'It says so.'], [$result->state, $result->stored, $result->result]);
            self::assertSame($result->state, $this->state("inv-{$second}"));
        }
    }

    /** @return iterable<string, array{EffectOutcome, InvocationState}> */
    public static function lateOutcomes(): iterable
    {
        yield 'it happened' => [EffectOutcome::succeeded('It says so.'), InvocationState::Succeeded];
        yield 'it did not happen' => [EffectOutcome::failed('It says so.'), InvocationState::Unknown];
        yield 'the provider cancelled it' => [EffectOutcome::cancelled('It says so.'), InvocationState::Unknown];
    }

    /** @param Closure(self): DatabaseCheckpoints $worker */
    #[Test]
    #[DataProvider('endsThatAreNotStored')]
    public function theCallerLearnsWhatHappenedAlsoWhenTheStoreDoesNot(Closure $worker, Closure $meanwhile, InvocationState $stored, ?\RuntimeException $failure): void
    {
        $result = $this->execute(
            effect: function () use ($meanwhile): EffectOutcome {
                $meanwhile($this);

                return EffectOutcome::succeeded('Thank you.', 'receipt-981');
            },
            worker: $worker($this),
        );

        self::assertEquals(new ExecutionResult(reason: ExecutionReason::EffectRan, state: InvocationState::Succeeded, result: 'Thank you.', reference: 'receipt-981', failure: $failure), $result);
        self::assertSame($stored, $this->state('inv-1'));
        $this->assertReported(Disruption::EndNotStored, $failure === null ? null : $failure::class);
    }

    /** @return iterable<string, array{Closure(self): DatabaseCheckpoints, Closure(self): void, InvocationState, ?\RuntimeException}> */
    public static function endsThatAreNotStored(): iterable
    {
        $worker = static fn(self $test): DatabaseCheckpoints => $test->worker();
        $nothing = static function (): void {};

        yield 'another worker took it over' => [$worker, static fn(self $test) => $test->takeOver(), InvocationState::Unknown, null];
        yield 'the clock fails' => [$worker, static function (self $test): void {
            $works = $test->clock;
            $reads = 0;
            $test->clock = static function () use ($works, &$reads): DateTimeImmutable {
                return ++$reads === 1 ? throw new \RuntimeException('The clock is not there.') : $works();
            };
        }, InvocationState::Running, new \RuntimeException('The clock is not there.')];
        yield 'the answer of the store is lost' => [static fn(self $test): DatabaseCheckpoints => $test->worker(new AfterStatement(4, self::connectionLost(...))), $nothing, InvocationState::Succeeded, new \RuntimeException('The connection is gone.')];
    }

    #[Test]
    public function theAnswerHasTheFirstFailureAndEachOneIsReported(): void
    {
        $result = $this->execute(
            effect: static fn(): never => throw new \LogicException('The provider answered with text that nobody expects.'),
            worker: $this->worker(new AfterStatement(4, self::connectionLost(...))),
        );

        self::assertEquals(
            new ExecutionResult(ExecutionReason::EffectRan, InvocationState::Unknown, failure: new \LogicException('The provider answered with text that nobody expects.')),
            $result,
        );
        $this->assertReported(Disruption::EffectFailed, \LogicException::class);
        $this->assertReported(Disruption::EndNotStored, \RuntimeException::class);
    }

    #[Test]
    #[Group('fail-closed')]
    public function theAnswerKeepsTheReasonOfTheRefusalWhenTheStoreFailsAfterIt(): void
    {
        $this->policy = new CallbackPolicy(static fn(): never => throw new \LogicException('The policy has a mistake.'));
        $result = $this->execute(worker: $this->worker(new AfterStatement(2, self::connectionLost(...))));

        self::assertEquals(new ExecutionResult(ExecutionReason::Unavailable, InvocationState::CancelledLocal, failure: new \LogicException('The policy has a mistake.')), $result);
        $this->assertReported(Disruption::CheckFailed, \LogicException::class);
        $this->assertReported(Disruption::CheckFailed, \RuntimeException::class);
    }

    #[Test]
    public function anEventDoesNotSayWhereAFileIs(): void
    {
        $this->execute(effect: static fn(): never => throw new class ('The provider is down.') extends \RuntimeException {});

        $this->assertReported(Disruption::EffectFailed, 'RuntimeException@anonymous');
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRefusalThatTheStoreDoesNotConfirmStaysARefusal(): void
    {
        $this->policy = new CallbackPolicy(static fn(): bool => false);
        $result = $this->execute(worker: $this->worker(new AfterStatement(2, self::connectionLost(...))));

        self::assertEquals(new ExecutionResult(ExecutionReason::PolicyRefused, InvocationState::Denied, failure: new \RuntimeException('The connection is gone.')), $result);
        self::assertSame([], $this->payments);
        $this->assertReported(Disruption::CheckFailed, \RuntimeException::class);
    }

    /** The tables are in every backup, and an event goes where many people read. */
    #[Test]
    #[Group('fail-closed')]
    public function whatTheEffectGetsReturnsOrThrowsIsNeitherStoredNorReported(): void
    {
        $private = 'Ana owes the clinic 980.00.';
        $events = [];
        $executor = $this->executor(listener: static function (object $event) use (&$events): void {
            $events[] = $event;
        });
        $execute = fn(int $number, Closure $effect): ExecutionResult => $executor->execute(
            $this->context,
            (new Proposal(invocation: "inv-{$number}", key: "invoice-42-42-42-{$number}", attempt: "attempt-{$number}", arguments: ['note' => $private]))->proposal(),
            $effect,
        );

        self::assertSame($private, $execute(1, static fn(array $arguments): EffectOutcome => EffectOutcome::succeeded($arguments['note'], 'receipt-981'))->result);
        self::assertSame($private, $execute(2, static fn(array $arguments): never => throw new \RuntimeException($private))->failure?->getMessage());

        $rows = $this->db->open()->executeQuery('SELECT * FROM kc_ai_agent_checkpoint')->fetchAllAssociative();
        self::assertSame([2, 1], [\count($rows), \count($events)]);
        self::assertStringNotContainsString($private, print_r([$rows, $events], true));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aListenerThatFailsChangesNothing(): void
    {
        $fails = static fn(): never => throw new \RuntimeException('The dispatcher is down.');
        $this->policy = new CallbackPolicy(fn(): bool => $this->policy->calls === 1 ? throw new \RuntimeException('The policy server is down.') : true);

        $refused = $this->executor(listener: $fails)->execute($this->context, Proposal::number(1)->proposal(), $this->pay(...));
        self::assertEquals(new ExecutionResult(reason: ExecutionReason::Unavailable, state: InvocationState::CancelledLocal, stored: true, failure: new \RuntimeException('The policy server is down.')), $refused);
        $ran = $this->executor(listener: $fails)->execute($this->context, Proposal::number(2)->proposal(), static fn(): never => throw new \LogicException('It broke.'));
        self::assertEquals(new ExecutionResult(reason: ExecutionReason::EffectRan, state: InvocationState::Unknown, stored: true, failure: new \LogicException('It broke.')), $ran);
        self::assertSame([], $this->payments);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRequestThatComesAgainGetsTheStateAndRunsNothing(): void
    {
        foreach (InvocationState::cases() as $number => $state) {
            $held = $this->bring($this->worker(), $state, Proposal::number($number));
            $again = new Proposal(invocation: "again-{$number}", key: $held->identity->idempotencyKey, attempt: "again-{$number}");

            self::assertEquals(new ExecutionResult(reason: ExecutionReason::Repeated, state: $state, stored: true), $this->execute($again));
            self::assertEquals($held, $this->worker()->load('acme', "inv-{$number}"));
        }
        self::assertSame([0, []], [$this->policy->calls, $this->payments]);
    }

    #[Test]
    public function aRequestThatWasPaidIsStillPaidAfterItsExpiry(): void
    {
        $this->execute();
        $this->now = 1_000;

        self::assertEquals(
            new ExecutionResult(reason: ExecutionReason::Repeated, state: InvocationState::Succeeded, stored: true, reference: 'receipt-981'),
            $this->execute(),
        );
        self::assertCount(1, $this->payments);
    }

    #[Test]
    public function aRequestWhoseRecordWasDeletedMeanwhileHasNoState(): void
    {
        $this->bring($this->worker(), InvocationState::Succeeded);
        $deletes = new AfterStatement(1, fn() => $this->db->open()->executeStatement('DELETE FROM kc_ai_agent_checkpoint'));

        self::assertEquals(new ExecutionResult(ExecutionReason::Repeated), $this->execute(worker: $this->worker($deletes)));
        self::assertSame([], $this->payments);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('conflicts')]
    public function anotherRequestUnderTheSameIdsIsAConflict(Proposal $other): void
    {
        $held = $this->bring($this->worker(), InvocationState::Succeeded);
        $this->context = $other->context();

        self::assertEquals(new ExecutionResult(ExecutionReason::Conflict), $this->execute($other));
        self::assertEquals($held, $this->worker()->load('acme', 'inv-1'));
        self::assertSame([0, []], [$this->policy->calls, $this->payments]);
    }

    /** @return iterable<string, array{Proposal}> */
    public static function conflicts(): iterable
    {
        yield 'other arguments' => [new Proposal(invocation: 'inv-2', attempt: 'attempt-2', arguments: ['invoice' => '43'])];
        yield 'another person' => [new Proposal(invocation: 'inv-2', attempt: 'attempt-2', person: 'eve')];
        yield 'a new key with a used invocation id' => [new Proposal(key: 'invoice-43-43-43-43', attempt: 'attempt-2')];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('strangers')]
    public function withoutAPersonOfATenantNothingIsStored(?Identity $identity): void
    {
        $this->context = new SyntheticContext($identity);

        self::assertEquals(new ExecutionResult(ExecutionReason::Unauthenticated), $this->execute());
        self::assertSame([0, []], [$this->policy->calls, $this->payments]);
        self::assertEquals(0, $this->invocations());
    }

    /** @return iterable<string, array{?Identity}> */
    public static function strangers(): iterable
    {
        yield 'nobody' => [null];
        yield 'an anonymous visitor' => [new SyntheticIdentity('ana', 'acme', anonymous: true)];
        yield 'a person without a tenant' => [new SyntheticIdentity('ana', null)];
    }

    #[Test]
    #[Group('fail-closed')]
    public function aContextThatFailsRefusesTheRequest(): void
    {
        $this->context = self::createStub(ContextStorage::class);
        $this->context->method('find')->willThrowException(new \RuntimeException('The session is not there.'));

        self::assertEquals(new ExecutionResult(ExecutionReason::Unavailable, failure: new \RuntimeException('The session is not there.')), $this->execute());
        self::assertEquals([0, []], [$this->invocations(), $this->payments]);
        $this->assertReported(Disruption::CheckFailed, \RuntimeException::class, tenant: null);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('openings')]
    public function aTransactionOfTheApplicationIsAMistakeAndNotAnAnswer(bool $isInThePolicy, ?InvocationState $left): void
    {
        $session = $this->db->open();
        $this->policy = new CallbackPolicy(static function () use ($isInThePolicy, $session): bool {
            if ($isInThePolicy) {
                $session->beginTransaction();
            }

            return true;
        });
        if (!$isInThePolicy) {
            $session->beginTransaction();
        }

        try {
            $this->execute(worker: $this->store($session));
            self::fail('Nothing can be stored inside a transaction of the application.');
        } catch (OpenTransactionException) {
            $session->rollBack();
        }
        self::assertSame([$left, []], [$this->state('inv-1'), $this->payments]);
    }

    /** @return iterable<string, array{bool, ?InvocationState}> */
    public static function openings(): iterable
    {
        yield 'that was open before' => [false, null];
        yield 'that the policy left open' => [true, InvocationState::Proposed];
    }

    /** Whoever rolls such a transaction back would undo the claim too, and the same request would run the effect again. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('foreignTransactions')]
    public function aTransactionThatTheConnectionDidNotBeginIsAMistakeToo(Closure $begin): void
    {
        $session = $this->db->open();
        $begin($session);

        try {
            $this->execute(worker: $this->store($session));
            self::fail('Nothing can be stored inside a transaction of the application.');
        } catch (OpenTransactionException) {
            self::assertSame([], $this->payments);
        }
    }

    /** PDO calls a PostgreSQL session that was lost a transaction too. Nobody can end that one, so it is a failure of the store. */
    #[Test]
    #[Group('fail-closed')]
    public function aLostSessionIsAFailureAndNoOpenTransaction(): void
    {
        $session = $this->db->open();
        $session->executeStatement('BEGIN');
        $lost = self::createStub(Connection::class);
        $lost->method('nativeConnection')->willReturn($session->nativeConnection());
        $lost->method('ping')->willReturn(false);
        $lost->method('insert')->willThrowException(ConnectionException::connectionLost());

        self::assertEquals(new ExecutionResult(ExecutionReason::Unavailable, failure: ConnectionException::connectionLost()), $this->execute(worker: $this->store($lost)));
        self::assertSame([], $this->payments);
        $this->assertReported(Disruption::CheckFailed, ConnectionException::class);
    }

    /** @return iterable<string, array{Closure(Connection): mixed}> */
    public static function foreignTransactions(): iterable
    {
        yield 'a statement' => [static fn(Connection $session): int => $session->executeStatement('BEGIN')];
        yield 'the PDO handle' => [static fn(Connection $session): bool => $session->nativeConnection() instanceof \PDO && $session->nativeConnection()->beginTransaction()];
        yield 'a session that does not commit by itself' => [static fn(Connection $session): int => $session->executeStatement(TestDatabase::transactionWithoutABegin($session))];
    }

    #[Test]
    public function anEffectThatLeavesATransactionOpenKeepsItsResult(): void
    {
        $session = $this->db->open();
        $result = $this->execute(worker: $this->store($session), effect: static function () use ($session): EffectOutcome {
            $session->beginTransaction();

            return EffectOutcome::succeeded('Thank you.');
        });
        $session->rollBack();

        self::assertSame([ExecutionReason::EffectRan, InvocationState::Succeeded, false, 'Thank you.'], [$result->reason, $result->state, $result->stored, $result->result]);
        self::assertInstanceOf(OpenTransactionException::class, $result->failure);
        self::assertSame(InvocationState::Running, $this->state('inv-1'));
        $this->assertReported(Disruption::EndNotStored, OpenTransactionException::class);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aDamagedRecordUnderTheKeyIsNotAnAnswer(): void
    {
        $this->bring($this->worker(), InvocationState::Succeeded);
        $this->db->open()->executeStatement("UPDATE kc_ai_agent_checkpoint SET actor_id = 'eve'");

        try {
            $this->execute();
            self::fail('Nobody can say what a damaged record holds.');
        } catch (CorruptRecordException) {
            self::assertSame([], $this->payments);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    #[Group('process')]
    public function oneOfManyProcessesPays(): void
    {
        $provider = new Provider();
        $answers = Race::run(8, function (int $index) use ($provider): Closure {
            $executor = $this->executor();
            $proposal = (new Proposal(invocation: "inv-{$index}", attempt: "attempt-{$index}"))->proposal();
            $pay = static fn(): EffectOutcome => EffectOutcome::succeeded(null, $provider->pay("attempt-{$index}"));

            return fn(): string => $executor->execute($this->context, $proposal, $pay)->reason->name;
        });
        $payments = $provider->payments();
        $provider->close();
        sort($answers);

        self::assertSame(['EffectRan', ...array_fill(0, 7, 'Repeated')], $answers);
        self::assertSame([$this->worker()->holder((new Proposal())->checkpoint())?->identity->attemptId], $payments);
    }

    /** @param ?Closure $effect what runs instead of a payment */
    private function execute(Proposal $proposal = new Proposal(), ?Closure $effect = null, ?DatabaseCheckpoints $worker = null): ExecutionResult
    {
        return $this->executor($worker)->execute($this->context, $proposal->proposal(), $effect ?? $this->pay(...));
    }

    /**
     * A call during which something happens after a statement, or while the policy answers a question.
     *
     * @param Closure(): void $happens
     */
    private function executeWhile(Proposal $proposal, int $statement, int $question, Closure $happens): ExecutionResult
    {
        $this->policy = new CallbackPolicy(function () use ($question, $happens): bool {
            if ($this->policy->calls === $question) {
                $happens();
            }

            return true;
        });

        return $this->execute($proposal, worker: $this->worker(new AfterStatement($statement, $happens)));
    }

    /** @param ?Closure(object): void $listener */
    private function executor(?DatabaseCheckpoints $worker = null, ?Closure $listener = null): InvocationExecutor
    {
        return new InvocationExecutor(
            store: $worker ?? $this->worker(),
            policy: $this->policy,
            authority: self::createStub(ReconciliationAuthority::class),
            now: fn(): DateTimeImmutable => ($this->clock)(),
            listener: $listener ?? $this->listen(...),
        );
    }

    /** @param array<string, mixed> $arguments */
    private function pay(array $arguments): EffectOutcome
    {
        $this->payments[] = $arguments;

        return EffectOutcome::succeeded(result: 'Thank you.', reference: 'receipt-981');
    }

    private function state(string $invocation): ?InvocationState
    {
        return $this->worker()->load('acme', $invocation)?->state;
    }

    private function invocations(): mixed
    {
        return $this->db->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_agent_checkpoint')->fetchOne();
    }
}
