<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Core\InvocationExecutor;
use KaririCode\AI\Agent\Enum\Disruption;
use KaririCode\AI\Agent\Enum\ExecutionReason;
use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\Exception\OpenTransactionException;
use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Tests\Support\CallbackAuthority;
use KaririCode\AI\Agent\Tests\Support\CallbackPolicy;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\AI\Agent\Tests\Support\TestDatabase;
use KaririCode\AI\Agent\ValueObject\EffectOutcome;
use KaririCode\AI\Agent\ValueObject\ExecutionResult;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Exception\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/** What recover() makes of an invocation that another worker left: INVOCATION_LIFECYCLE.md, "Recovery". */
final class RecoveryTest extends StoreTestCase
{
    private const string LIFECYCLE = __DIR__ . '/../../docs/architecture/INVOCATION_LIFECYCLE.md';

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('left')]
    public function itEndsWhatWasNotSentAndAsksAboutTheRest(InvocationState $left, ?ReconciliationRecord $evidence, InvocationState $end, int $questions): void
    {
        $held = $this->bring($this->worker(), $left);
        $this->now = 5_000;   // the lease ended, and the authorization expired
        $authority = new CallbackAuthority(static fn(): ?ReconciliationRecord => $evidence);

        self::assertSame(1, $this->executor($authority)->recover(10));
        $stored = $this->worker()->load('acme', 'inv-1');
        self::assertSame([$end, $questions === 0 ? null : $evidence?->reference], [$stored?->state, $stored?->reference]);
        self::assertEquals(array_fill(0, $questions, [$held->identity, $held->binding]), $authority->questions);
    }

    /** @return iterable<string, array{InvocationState, ?ReconciliationRecord, InvocationState, int}> */
    public static function left(): iterable
    {
        $paid = ReconciliationRecord::happened('receipt-981');
        $notPaid = ReconciliationRecord::didNotHappen('audit-7');

        yield 'proposed' => [InvocationState::Proposed, $paid, InvocationState::CancelledLocal, 0];
        yield 'authorized' => [InvocationState::Authorized, $paid, InvocationState::CancelledLocal, 0];
        yield 'running, and it happened' => [InvocationState::Running, $paid, InvocationState::Succeeded, 1];
        yield 'running, and it did not happen' => [InvocationState::Running, $notPaid, InvocationState::Failed, 1];
        yield 'running, and nobody knows yet' => [InvocationState::Running, null, InvocationState::Unknown, 1];
        yield 'unknown, and it happened' => [InvocationState::Unknown, $paid, InvocationState::Succeeded, 1];
        yield 'unknown, and it did not happen' => [InvocationState::Unknown, $notPaid, InvocationState::Failed, 1];
    }

    #[Test]
    public function itLeavesAWorkerItsTime(): void
    {
        $this->bring($this->worker(), InvocationState::Running);
        $this->now = 129;

        self::assertSame(0, $this->executor(self::paid())->recover(10));
        self::assertSame(InvocationState::Running, $this->worker()->load('acme', 'inv-1')?->state);
    }

    #[Test]
    #[DataProvider('silences')]
    public function itStopsToAskAfterTheLastPass(Closure $silence, bool $fails): void
    {
        $this->bring($this->worker(), InvocationState::Running);
        $authority = new CallbackAuthority($silence);
        $asked = [];
        for ($this->now = 100; $this->now <= 10_000; $this->now += 10) {
            if ($this->executor($authority)->recover(10) === 1) {
                $asked[] = $this->now;
            }
        }

        for ($question = 0; $fails && $question < 4; ++$question) {
            $this->assertReported(Disruption::AuthorityFailed, \RuntimeException::class);
        }
        self::assertSame([130, 160, 220, 340], $asked);
        self::assertCount(4, $authority->questions);
        self::assertSame(InvocationState::Unknown, $this->worker()->load('acme', 'inv-1')?->state);
    }

    /** @return iterable<string, array{Closure(): ?ReconciliationRecord, bool}> */
    public static function silences(): iterable
    {
        yield 'the provider finds nothing' => [static fn(): ?ReconciliationRecord => null, false];
        yield 'the provider is down' => [static fn(): never => throw new \RuntimeException('The provider is down.'), true];
    }

    #[Test]
    public function onePassMoreEndsWhatWaitsForAPerson(): void
    {
        $this->bring($this->worker(), InvocationState::Running);
        $silent = $this->executor(new CallbackAuthority(static fn(): ?ReconciliationRecord => null));
        $waiting = [];
        foreach ([130, 160, 220, 340, 579] as $this->now) {
            $silent->recover(10);
            $waiting[] = $this->waitingForAPerson();
        }
        self::assertSame([[], [], [], ['inv-1'], ['inv-1']], $waiting);

        $executor = $this->executor(self::paid(), $this->store($this->db->open(), reconciliations: 5));
        self::assertSame(0, $executor->recover(10));
        $this->now = 580;
        self::assertSame(1, $executor->recover(10));
        self::assertSame(InvocationState::Succeeded, $this->worker()->load('acme', 'inv-1')?->state);
        self::assertSame([], $this->waitingForAPerson());
    }

    #[Test]
    public function aFailureOfTheAuthorityStopsNoOtherInvocation(): void
    {
        foreach ([1, 2, 3] as $number) {
            $this->bring($this->worker(), InvocationState::Running, Proposal::number($number));
        }
        $this->now = 130;
        $authority = new CallbackAuthority(static fn(InvocationIdentity $identity): ?ReconciliationRecord => $identity->invocationId === 'inv-1'
            ? throw new \RuntimeException('The provider does not answer.')
            : ReconciliationRecord::happened("receipt-{$identity->invocationId}"));

        self::assertSame(3, $this->executor($authority)->recover(10));
        self::assertSame(
            [InvocationState::Unknown, InvocationState::Succeeded, InvocationState::Succeeded],
            array_map(fn(int $number): ?InvocationState => $this->worker()->load('acme', "inv-{$number}")?->state, [1, 2, 3]),
        );
        $this->assertReported(Disruption::AuthorityFailed, \RuntimeException::class);
    }

    #[Test]
    public function itTakesNoMoreThanItMay(): void
    {
        foreach ([1, 2, 3] as $number) {
            $this->bring($this->worker(), InvocationState::Running, Proposal::number($number));
        }
        $this->now = 130;
        $executor = $this->executor(new CallbackAuthority(static fn(): ?ReconciliationRecord => null));

        self::assertSame([0, 0, 2, 1, 0], array_map($executor->recover(...), [-1, 0, 2, 2, 2]));
    }

    #[Test]
    #[Group('fail-closed')]
    public function oneReceiptEndsOneInvocation(): void
    {
        $this->bring($this->worker(), InvocationState::Running, Proposal::number(1));
        $this->now = 101;
        $this->bring($this->worker(), InvocationState::Running, Proposal::number(2));
        $this->now = 131;
        $this->executor(self::paid())->recover(10);

        self::assertSame(InvocationState::Succeeded, $this->worker()->load('acme', 'inv-1')?->state);
        self::assertSame(InvocationState::Unknown, $this->worker()->load('acme', 'inv-2')?->state);
        $this->assertReported(Disruption::EvidenceRefused, invocation: 'inv-2');
    }

    #[Test]
    #[Group('fail-closed')]
    public function evidenceThatContradictsAnEndIsReportedAndChangesNothing(): void
    {
        $this->bring($this->worker(), InvocationState::Running);
        $this->now = 130;
        $slow = new CallbackAuthority(function (): ?ReconciliationRecord {
            // While the first worker waits for its answer, its lease ends, and a second one hears that nothing was paid.
            $this->now = 160;
            $this->executor(new CallbackAuthority(static fn(): ?ReconciliationRecord => ReconciliationRecord::didNotHappen('audit-7')))->recover(1);

            return ReconciliationRecord::happened('receipt-981');
        });
        $this->executor($slow)->recover(1);

        self::assertSame(InvocationState::Failed, $this->worker()->load('acme', 'inv-1')?->state);
        self::assertEquals(2, $this->db->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_agent_evidence')->fetchOne());
        $this->assertReported(Disruption::EvidenceRefused);
    }

    #[Test]
    public function aRequestThatComesAgainLearnsWhatRecoveryFound(): void
    {
        $this->bring($this->worker(), InvocationState::Running);
        $this->now = 130;
        $executor = $this->executor(self::paid());
        $executor->recover(10);

        self::assertEquals(
            new ExecutionResult(reason: ExecutionReason::Repeated, state: InvocationState::Succeeded, stored: true, reference: 'receipt-981'),
            $executor->execute((new Proposal())->context(), (new Proposal())->proposal(), static fn(): EffectOutcome => EffectOutcome::failed('It ran twice.')),
        );
    }

    #[Test]
    #[Group('fail-closed')]
    public function aDamagedRecordIsAnExceptionAndTheNextCallGoesOn(): void
    {
        $this->bring($this->worker(), InvocationState::Running, Proposal::number(1));
        $this->now = 101;
        $this->bring($this->worker(), InvocationState::Running, Proposal::number(2));
        $this->db->open()->executeStatement("UPDATE kc_ai_agent_checkpoint SET tenant_id = 'globex' WHERE invocation_id = 'inv-1'");
        $this->now = 131;
        $authority = self::paid();

        try {
            $this->executor($authority)->recover(10);
            self::fail('Nobody knows whose invocation this is.');
        } catch (CorruptRecordException) {
            self::assertSame([], $authority->questions);
        }
        self::assertSame(1, $this->executor($authority)->recover(10));
        self::assertSame(InvocationState::Succeeded, $this->worker()->load('acme', 'inv-2')?->state);
    }

    #[Test]
    #[Group('fail-closed')]
    public function anOpenTransactionIsAMistake(): void
    {
        $this->bring($this->worker(), InvocationState::Running);
        $this->now = 130;
        $session = $this->db->open();
        $session->beginTransaction();
        $authority = self::paid();

        try {
            $this->executor($authority, $this->store($session))->recover(10);
            self::fail('Nothing can be stored inside a transaction of the application.');
        } catch (OpenTransactionException) {
            $session->rollBack();
        }
        self::assertSame([], $authority->questions);
    }

    /** The look for an invocation begins a transaction there, and MySQL would show the same row in it for ever. */
    #[Test]
    #[Group('fail-closed')]
    public function aSessionThatDoesNotCommitByItselfTakesNothingOver(): void
    {
        $this->bring($this->worker(), InvocationState::Running);
        $this->now = 130;
        $session = $this->db->open();
        $session->executeStatement(TestDatabase::transactionWithoutABegin($session));
        $authority = self::paid();

        try {
            $this->executor($authority, $this->store($session))->recover(10);
            self::fail('Nothing can be stored in a session that does not commit.');
        } catch (OpenTransactionException) {
            self::assertSame([], $authority->questions);
        }
    }

    /** A replica that lags still shows what another worker took over on the primary server. */
    #[Test]
    public function aReadThatIsBehindDoesNotKeepRecoveryForEver(): void
    {
        $this->bring($this->worker(), InvocationState::Running);
        $this->now = 130;
        $old = $this->db->open()->executeQuery('SELECT * FROM kc_ai_agent_checkpoint')->fetchAssociative();
        self::assertIsArray($old);
        self::assertNotNull($this->worker()->takeOver());
        $primary = $this->db->open();
        $behind = self::createStub(Connection::class);
        $behind->method('executeQuery')->willReturnCallback(static fn(): CachedResult => new CachedResult([$old]));
        $behind->method('executeStatement')->willReturnCallback($primary->executeStatement(...));

        self::assertNull($this->store($behind)->takeOver());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aStoreThatFailsIsNotAnEmptyOne(): void
    {
        $executor = $this->executor(self::paid());
        $admin = $this->db->open();
        $admin->executeStatement('ALTER TABLE kc_ai_agent_checkpoint RENAME TO away');

        try {
            $executor->recover(10);
            self::fail('Nobody knows what is left.');
        } catch (QueryException) {
            $admin->executeStatement('ALTER TABLE away RENAME TO kc_ai_agent_checkpoint');
        }
        self::assertSame(0, $executor->recover(10));
    }

    /** @return list<mixed> what the query of INVOCATION_LIFECYCLE.md finds, as a person copies it, after four passes */
    private function waitingForAPerson(): array
    {
        self::assertSame(1, preg_match_all('/^```sql\n(.+?);\n```$/ms', (string) file_get_contents(self::LIFECYCLE), $examples));

        return array_column($this->db->open()->executeQuery($examples[1][0] ?? '', [4])->fetchAllAssociative(), 'invocation_id');
    }

    private static function paid(): CallbackAuthority
    {
        return new CallbackAuthority(static fn(): ?ReconciliationRecord => ReconciliationRecord::happened('receipt-981'));
    }

    private function executor(CallbackAuthority $authority, ?DatabaseCheckpoints $worker = null): InvocationExecutor
    {
        return new InvocationExecutor(
            store: $worker ?? $this->worker(),
            policy: new CallbackPolicy(static fn(): bool => true),
            authority: $authority,
            now: fn(): DateTimeImmutable => ($this->clock)(),
            listener: $this->listen(...),
        );
    }
}
