<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use Closure;
use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Enum\PersistenceOutcome;
use KaririCode\AI\Agent\Tests\Support\AfterStatement;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\AI\Agent\Tests\Support\SourceTree;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Exception\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/** What evidence does to an invocation, and what is kept of it: INVOCATION_LIFECYCLE.md, "Evidence". */
final class EvidenceTest extends StoreTestCase
{
    #[Test]
    #[DataProvider('claims')]
    public function evidenceEndsAnUnknownInvocationWhoeverBringsIt(bool $happened, InvocationState $end): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        $worker = $this->worker();
        $this->now = 140;

        self::assertSame(PersistenceOutcome::Saved, $worker->reconcile($unknown, self::evidence('receipt-981', $happened)));
        $ended = $worker->load('acme', 'inv-1');
        self::assertSame([$end, 'receipt-981', $unknown->revision + 1, $unknown->fence], [$ended?->state, $ended?->reference, $ended?->revision, $ended?->fence]);
        self::assertSame(['receipt-981' => $happened ? 'happened at 140' : 'did not happen at 140'], $this->kept());
    }

    /** @return iterable<string, array{bool, InvocationState}> */
    public static function claims(): iterable
    {
        yield 'it happened' => [true, InvocationState::Succeeded];
        yield 'it did not happen' => [false, InvocationState::Failed];
    }

    #[Test]
    public function evidenceDoesNotNeedTheNewestRecord(): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        $this->now = 130;
        self::assertNotNull($this->worker()->takeOver());

        self::assertSame(PersistenceOutcome::Saved, $this->worker()->reconcile($unknown, self::evidence('receipt-981')));
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('ends')]
    public function evidenceChangesNoEndButIsKept(InvocationState $end, bool $happened, PersistenceOutcome $answer): void
    {
        $ended = $this->bring($this->worker(), $end);
        $this->now = 140;

        self::assertSame($answer, $this->worker()->reconcile($ended, self::evidence('audit-7', $happened)));
        self::assertEquals($ended, $this->worker()->load('acme', 'inv-1'));
        self::assertSame(['audit-7' => $happened ? 'happened at 140' : 'did not happen at 140'], $this->kept());
    }

    /** @return iterable<string, array{InvocationState, bool, PersistenceOutcome}> */
    public static function ends(): iterable
    {
        foreach (self::finalStates() as $name => [$end]) {
            $didHappen = $end === InvocationState::Succeeded;
            yield "{$name}: it happened" => [$end, true, $didHappen ? PersistenceOutcome::Replayed : PersistenceOutcome::Conflict];
            yield "{$name}: it did not happen" => [$end, false, $didHappen ? PersistenceOutcome::Conflict : PersistenceOutcome::Replayed];
        }
    }

    #[Test]
    public function theSameEvidenceIsRecognisedAndKeptOnce(): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        self::assertSame(PersistenceOutcome::Saved, $this->worker()->reconcile($unknown, self::evidence('receipt-981')));
        $this->now = 200;

        self::assertSame(PersistenceOutcome::Replayed, $this->worker()->reconcile($unknown, self::evidence('receipt-981')));
        self::assertSame(['receipt-981' => 'happened at 100'], $this->kept());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aProviderThatContradictsItselfLeavesBothAnswers(): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        self::assertSame(PersistenceOutcome::Saved, $this->worker()->reconcile($unknown, self::evidence('receipt-981')));
        $this->now = 200;

        self::assertSame(PersistenceOutcome::Conflict, $this->worker()->reconcile($unknown, self::evidence('receipt-981', false)));
        self::assertSame(PersistenceOutcome::Conflict, $this->worker()->reconcile($unknown, self::evidence('audit-7', false)));
        self::assertSame(InvocationState::Succeeded, $this->worker()->load('acme', 'inv-1')?->state);
        self::assertSame(['audit-7' => 'did not happen at 200', 'receipt-981' => 'happened at 100, did not happen at 200'], $this->kept());
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('firstUses')]
    public function aReferenceBelongsToTheFirstInvocation(Closure $firstUse): void
    {
        $firstUse($this);
        $second = $this->bring($this->worker(), InvocationState::Unknown, self::anotherPayment());
        $before = $this->kept();

        foreach ([true, false] as $happened) {
            self::assertSame(PersistenceOutcome::Denied, $this->worker()->reconcile($second, self::evidence('receipt-981', $happened)));
        }
        self::assertEquals($second, $this->worker()->load('acme', 'inv-2'));
        self::assertSame($before, $this->kept());
    }

    /** @return iterable<string, array{Closure(self): void}> */
    public static function firstUses(): iterable
    {
        yield 'as evidence' => [static function (self $test): void {
            $test->worker()->reconcile($test->bring($test->worker(), InvocationState::Unknown), self::evidence('receipt-981'));
        }];
        yield 'as evidence against an end' => [static function (self $test): void {
            $test->worker()->reconcile($test->bring($test->worker(), InvocationState::Failed), self::evidence('receipt-981'));
        }];
        yield 'as the id that its effect returned' => [static function (self $test): void {
            $worker = $test->worker();
            $worker->commit($test->bring($worker, InvocationState::Running), InvocationState::Succeeded, 'receipt-981');
        }];
    }

    /**
     * A second worker brings the same reference for its own invocation, after each statement that the first worker runs
     * before it writes. A server lets it in, and it wins; SQLite lets one transaction write at a time, so the first wins.
     */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('moments')]
    public function aReferenceProvesOneInvocationWheneverTheSecondWorkerComes(int $statement): void
    {
        $first = $this->bring($this->worker(), InvocationState::Unknown);
        $second = $this->bring($this->worker(), InvocationState::Unknown, self::anotherPayment());
        $answers = [];
        $comesIn = new AfterStatement($statement, function () use ($second, &$answers): void {
            try {
                $answers['inv-2'] = $this->store($this->db->impatient())->reconcile($second, self::evidence('receipt-981'));
            } catch (QueryException) {
                $answers['inv-2'] = PersistenceOutcome::Denied;
            }
        });
        $answers['inv-1'] = $this->worker($comesIn)->reconcile($first, self::evidence('receipt-981'));

        $winner = array_search(PersistenceOutcome::Saved, $answers, true);
        self::assertIsString($winner);
        self::assertSame([$winner => PersistenceOutcome::Saved], array_filter($answers, static fn(PersistenceOutcome $answer): bool => $answer !== PersistenceOutcome::Denied));
        self::assertSame(InvocationState::Unknown, $this->worker()->load('acme', $winner === 'inv-1' ? 'inv-2' : 'inv-1')?->state);
        self::assertSame(hash('sha256', $winner), $this->db->open()->executeQuery('SELECT invocation_key FROM kc_ai_agent_evidence')->fetchOne());
    }

    /** @return iterable<string, array{int}> */
    public static function moments(): iterable
    {
        yield 'after the lock' => [1];
        yield 'after the record was read' => [2];
        yield 'after the look at the evidence' => [3];
        yield 'after the look at what effects returned' => [4];
    }

    #[Test]
    public function theIdThatAnEffectReturnedIsAlsoEvidenceForIt(): void
    {
        $worker = $this->worker();
        $ended = $worker->commit($this->bring($worker, InvocationState::Running), InvocationState::Succeeded, 'receipt-981');

        self::assertNotNull($ended);
        self::assertSame(PersistenceOutcome::Replayed, $worker->reconcile($ended, self::evidence('receipt-981')));
    }

    /** An end is never lost. SECURITY.md, "One receipt for two invocations", has the statement that finds the pair then. */
    #[Test]
    public function anEffectThatHappenedIsStoredEvenWhenItsIdIsUsed(): void
    {
        self::assertSame(PersistenceOutcome::Saved, $this->worker()->reconcile($this->bring($this->worker(), InvocationState::Unknown), self::evidence('receipt-981')));
        $worker = $this->worker();
        $endsWithIt = fn(Proposal $proposal): ?InvocationState => $worker->commit($this->bring($worker, InvocationState::Running, $proposal), InvocationState::Succeeded, 'receipt-981')?->state;

        self::assertSame(InvocationState::Succeeded, $endsWithIt(new Proposal(tenant: 'globex')));
        self::assertSame([], $this->pairs());

        self::assertSame(InvocationState::Succeeded, $endsWithIt(self::anotherPayment()));
        self::assertSame([['acme', 'receipt-981', 'inv-1', 'inv-2']], $this->pairs());

        self::assertSame(InvocationState::Succeeded, $endsWithIt(new Proposal(invocation: 'inv-3', key: 'invoice-44-44-44-44', attempt: 'attempt-3')));
        self::assertSame([['acme', 'receipt-981', 'inv-1', 'inv-2'], ['acme', 'receipt-981', 'inv-1', 'inv-3'], ['acme', 'receipt-981', 'inv-2', 'inv-3']], $this->pairs());
    }

    #[Test]
    public function anotherTenantCanHaveTheSameReference(): void
    {
        self::assertSame(PersistenceOutcome::Saved, $this->worker()->reconcile($this->bring($this->worker(), InvocationState::Unknown), self::evidence('receipt-981')));
        $globex = $this->bring($this->worker(), InvocationState::Unknown, new Proposal(tenant: 'globex'));

        self::assertSame(PersistenceOutcome::Saved, $this->worker()->reconcile($globex, self::evidence('receipt-981')));
    }

    #[Test]
    #[Group('fail-closed')]
    public function evidenceEndsOneInvocationAndNoOther(): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        $neighbour = $this->bring($this->worker(), InvocationState::Unknown, self::anotherPayment());
        $namesake = $this->bring($this->worker(), InvocationState::Unknown, new Proposal(tenant: 'globex'));

        self::assertSame(PersistenceOutcome::Saved, $this->worker()->reconcile($unknown, self::evidence('receipt-981')));
        self::assertEquals($neighbour, $this->worker()->load('acme', 'inv-2'));
        self::assertEquals($namesake, $this->worker()->load('globex', 'inv-1'));
    }

    /**
     * The races show it on a server. Here a double fails as the database does when another worker used the reference
     * between the look and the write.
     */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('collisions')]
    public function aReferenceThatAnotherWorkerUsedAtTheSameMomentIsDenied(bool $isTheReference): void
    {
        $found = self::createStub(Result::class);
        $found->method('fetchOne')->willReturn($isTheReference ? hash('sha256', 'inv-2') : false);
        $connection = self::createStub(Connection::class);
        $connection->method('transactional')->willThrowException($failure = QueryException::uniqueViolation());
        $connection->method('executeQuery')->willReturn($found);
        $store = $this->store($connection);
        $unknown = (new Proposal())->checkpoint()->stored(state: InvocationState::Unknown, revision: 3, fence: 1);

        try {
            self::assertSame(PersistenceOutcome::Denied, $store->reconcile($unknown, self::evidence('receipt-981')));
            self::assertTrue($isTheReference);
        } catch (QueryException $thrown) {
            self::assertFalse($isTheReference);
            self::assertSame($failure, $thrown);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function collisions(): iterable
    {
        yield 'the reference is used now' => [true];
        yield 'something else failed' => [false];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('held')]
    public function evidenceSaysNothingAboutWhatIsNotUnknownYet(InvocationState $state): void
    {
        $held = $this->bring($this->worker(), $state);

        self::assertSame(PersistenceOutcome::Conflict, $this->worker()->reconcile($held, self::evidence('receipt-981')));
        self::assertEquals($held, $this->worker()->load('acme', 'inv-1'));
        self::assertSame([], $this->kept());
    }

    /** @return iterable<string, array{InvocationState}> */
    public static function held(): iterable
    {
        yield 'proposed' => [InvocationState::Proposed];
        yield 'authorized' => [InvocationState::Authorized];
        yield 'running' => [InvocationState::Running];
    }

    #[Test]
    #[Group('fail-closed')]
    public function evidenceForAnotherRequestOrForNothingEndsNothing(): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        $other = (new Proposal(arguments: ['invoice' => '43']))->checkpoint()->stored(state: InvocationState::Unknown, revision: 3, fence: 1);
        $gone = (new Proposal(invocation: 'inv-9'))->checkpoint()->stored(state: InvocationState::Unknown, revision: 3, fence: 1);

        self::assertSame(PersistenceOutcome::Conflict, $this->worker()->reconcile($other, self::evidence('receipt-981')));
        self::assertSame(PersistenceOutcome::Conflict, $this->worker()->reconcile($gone, self::evidence('receipt-981')));
        self::assertEquals($unknown, $this->worker()->load('acme', 'inv-1'));
        self::assertSame([], $this->kept());
    }

    #[Test]
    #[Group('fail-closed')]
    public function evidenceThatCannotBeKeptEndsNothing(): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        $this->db->open()->executeStatement('DROP TABLE kc_ai_agent_evidence');

        try {
            $this->worker()->reconcile($unknown, self::evidence('receipt-981'));
            self::fail('Evidence that was not kept does not end an invocation.');
        } catch (QueryException) {
            self::assertEquals($unknown, $this->worker()->load('acme', 'inv-1'));
        }
    }

    private static function anotherPayment(): Proposal
    {
        return new Proposal(invocation: 'inv-2', key: 'invoice-43-43-43-43', attempt: 'attempt-2');
    }

    /** @return list<list<mixed>> what the statement of SECURITY.md finds: the tenant, the reference and the two invocations */
    private function pairs(): array
    {
        self::assertSame(1, \preg_match_all('/^```sql\n(.+?);\n```$/ms', SourceTree::read('SECURITY.md'), $statements));
        $pairs = [];
        foreach ($this->db->open()->executeQuery($statements[1][0] ?? '')->fetchAllNumeric() as [$tenant, $reference, $one, $other]) {
            $pairs[] = [$tenant, $reference, min($one, $other), max($one, $other)];
        }
        sort($pairs);

        return $pairs;
    }

    /** @return array<string, string> what each reference said, and at which second it said so first */
    private function kept(): array
    {
        $kept = [];
        foreach ($this->db->open()->executeQuery('SELECT reference, success_seen_at, absence_seen_at FROM kc_ai_agent_evidence')->fetchAllNumeric() as [$reference, $success, $absence]) {
            self::assertIsString($reference);
            $kept[$reference] = implode(', ', array_filter([
                \is_int($success) ? 'happened at ' . $success / 1_000_000 : '',
                \is_int($absence) ? 'did not happen at ' . $absence / 1_000_000 : '',
            ], static fn(string $said): bool => $said !== ''));
        }
        ksort($kept);

        return $kept;
    }

    private static function evidence(string $reference, bool $happened = true): ReconciliationRecord
    {
        return ($happened ? ReconciliationRecord::happened($reference) : ReconciliationRecord::didNotHappen($reference))
            ?? throw new \LogicException('The evidence of the test is not a valid one.');
    }
}
