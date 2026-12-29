<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\Exception\OpenTransactionException;
use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Invocation\InvocationIdentity;
use KaririCode\AI\Agent\Invocation\InvocationTarget;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\AI\Agent\Tests\Support\SyntheticContext;
use KaririCode\AI\Agent\Tests\Support\SyntheticIdentity;
use KaririCode\AI\Agent\ValueObject\InvocationLimits;
use KaririCode\Database\Exception\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/** What the store writes, for whom, and when it writes nothing. */
final class DatabaseCheckpointsTest extends StoreTestCase
{
    #[Test]
    public function aProposalIsStoredOnce(): void
    {
        $proposed = $this->bring($this->worker(), InvocationState::Proposed);

        self::assertSame(PersistenceOutcome::Replayed, $this->worker()->register($proposed));
        self::assertSame(PersistenceOutcome::Conflict, $this->worker()->register((new Proposal(invocation: 'inv-2'))->checkpoint()));
        self::assertSame(PersistenceOutcome::Conflict, $this->worker()->register((new Proposal(key: 'pay-invoice-42-0002'))->checkpoint()));
        self::assertEquals($proposed, $this->worker()->load('acme', 'inv-1'));
    }

    #[Test]
    public function anotherTenantHasInvocationsOfItsOwn(): void
    {
        $this->bring($this->worker(), InvocationState::Proposed);
        self::assertNull($this->worker()->load('globex', 'inv-1'));

        $this->bring($this->worker(), InvocationState::Authorized, new Proposal(tenant: 'globex'));
        self::assertSame(InvocationState::Proposed, $this->worker()->load('acme', 'inv-1')?->state);
        self::assertSame(InvocationState::Authorized, $this->worker()->load('globex', 'inv-1')?->state);
    }

    #[Test]
    public function eachStepIsReadAsItWasWritten(): void
    {
        $worker = $this->worker();
        foreach (InvocationState::cases() as $number => $state) {
            $held = $this->bring($worker, $state, new Proposal(invocation: "inv-{$number}", key: "pay-invoice-42-000{$number}", attempt: "attempt-{$number}"));

            self::assertEquals($held, $this->worker()->load('acme', "inv-{$number}"));
        }
    }

    #[Test]
    public function theLongestValuesComeBackWhole(): void
    {
        $identity = InvocationIdentity::from(
            invocationId: str_repeat('😀', 128),
            correlationId: str_repeat('é', 128),
            idempotencyKey: str_repeat('k', 255),
            attemptId: str_repeat('語', 128),
        );
        $target = InvocationTarget::fromDigest(
            action: str_repeat('😀', 128),
            resource: str_repeat('😀', 512),
            tool: str_repeat('ß', 128),
            argumentsDigest: hash('sha256', '{}'),
        );
        self::assertNotNull($identity);
        self::assertNotNull($target);
        $binding = AuthorizationBinding::capture(
            context: new SyntheticContext(new SyntheticIdentity(str_repeat('ã', 128), str_repeat('😀', 128))),
            target: $target,
            expiresAt: new DateTimeImmutable('9999-12-31 23:59:59.999999 UTC'),
            at: new DateTimeImmutable('@0'),
        );
        self::assertNotNull($binding);
        $proposed = InvocationCheckpoint::proposed($identity, $binding);

        self::assertSame(PersistenceOutcome::Inserted, $this->worker()->register($proposed));
        self::assertEquals($proposed, $this->worker()->load(str_repeat('😀', 128), str_repeat('😀', 128)));
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('changedColumns')]
    public function aRowThatSomebodyChangedIsRefused(string $column, int|string $value): void
    {
        $this->bring($this->worker(), InvocationState::Authorized);
        self::assertSame(1, $this->db->open()->executeStatement("UPDATE kc_ai_agent_checkpoint SET {$column} = ?", [$value]));

        $this->expectException(CorruptRecordException::class);
        $this->worker()->load($column === 'tenant_key' ? 'globex' : 'acme', 'inv-1');
    }

    /** @return iterable<string, array{string, int|string}> */
    public static function changedColumns(): iterable
    {
        yield 'the row of another tenant' => ['tenant_key', hash('sha256', 'globex')];
        yield 'tenant' => ['tenant_id', 'globex'];
        yield 'invocation' => ['invocation_id', 'inv-2'];
        yield 'correlation' => ['correlation_id', 'question-8'];
        yield 'key' => ['idempotency_key', 'pay-invoice-43-0001'];
        yield 'key hash' => ['replay_key', hash('sha256', 'pay-invoice-43-0001')];
        yield 'attempt' => ['attempt_id', 'attempt-2'];
        yield 'person' => ['actor_id', 'eve'];
        yield 'action' => ['target_action', 'invoice.refund'];
        yield 'resource' => ['target_resource', 'invoice/43'];
        yield 'tool' => ['target_tool', 'billing.refund_invoice'];
        yield 'arguments' => ['arguments_digest', hash('sha256', '{"invoice":"43"}')];
        yield 'expiry' => ['expires_at', 9_999_000_000];
        yield 'hash' => ['binding_hash', hash('sha256', 'another proposal')];
        yield 'state' => ['phase', 'finished'];
    }

    #[Test]
    #[Group('fail-closed')]
    public function onlyTheWorkerThatHoldsAnInvocationChangesIt(): void
    {
        $holder = $this->worker();
        $held = $this->bring($holder, InvocationState::Authorized);
        $other = $this->worker();

        self::assertNull($other->claim($held));
        self::assertNull($other->commit($held, InvocationObservation::DispatchProvenAbsent));
        self::assertEquals($held, $other->load('acme', 'inv-1'));
        self::assertNotNull($holder->claim($held));
    }

    #[Test]
    #[Group('fail-closed')]
    public function anOldRecordChangesNothing(): void
    {
        $worker = $this->worker();
        $proposed = $this->bring($worker, InvocationState::Proposed);
        $authorized = $worker->commit($proposed, InvocationObservation::AuthorizationVerified);

        self::assertNotNull($authorized);
        self::assertNull($worker->commit($proposed, InvocationObservation::AuthorizationDenied));
        self::assertNull($worker->takeOver($proposed));
        self::assertEquals($authorized, $worker->load('acme', 'inv-1'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRecordOfAnotherRequestChangesNothing(): void
    {
        $worker = $this->worker();
        $this->bring($worker, InvocationState::Authorized);
        $other = (new Proposal(arguments: '{"invoice":"43"}'))->checkpoint()->after(InvocationObservation::AuthorizationVerified);

        self::assertNotNull($other);
        self::assertNull($worker->claim($other));
        self::assertSame(InvocationState::Authorized, $worker->load('acme', 'inv-1')?->state);
    }

    #[Test]
    public function theClaimGivesTheDeadlineOfTheEffect(): void
    {
        $worker = $this->worker();
        $authorized = $this->bring($worker, InvocationState::Authorized);
        $this->now = 110;

        self::assertEquals(new DateTimeImmutable('@130'), $worker->claim($authorized)?->deadline);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aDispatchIsClaimedOnce(): void
    {
        $worker = $this->worker();
        $authorized = $this->bring($worker, InvocationState::Authorized);

        self::assertNotNull($worker->claim($authorized));
        self::assertNull($worker->claim($authorized));
        self::assertSame(InvocationState::Running, $worker->load('acme', 'inv-1')?->state);
    }

    #[Test]
    #[Group('fail-closed')]
    public function whatIsNotAuthorizedCannotBeClaimed(): void
    {
        $worker = $this->worker();
        $proposed = $this->bring($worker, InvocationState::Proposed);

        self::assertNull($worker->claim($proposed));
        self::assertEquals($proposed, $worker->load('acme', 'inv-1'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aStepIsNeitherAClaimNorEvidence(): void
    {
        $worker = $this->worker();
        $authorized = $this->bring($worker, InvocationState::Authorized);
        self::assertNull($worker->commit($authorized, InvocationObservation::DispatchClaimed));
        self::assertEquals($authorized, $worker->load('acme', 'inv-1'));

        $unknown = $worker->commit($worker->claim($authorized)->running ?? $authorized, InvocationObservation::OutcomeUncertain);
        self::assertNotNull($unknown);
        foreach ([InvocationObservation::ReconciledSuccess, InvocationObservation::ReconciledAbsence, InvocationObservation::ReconciliationEscalated] as $fact) {
            self::assertNull($worker->commit($unknown, $fact));
        }
        self::assertEquals($unknown, $worker->load('acme', 'inv-1'));
    }

    #[Test]
    #[DataProvider('left')]
    public function aWorkerThatTakesOverSaysOnlyWhatItCanKnow(InvocationState $left, InvocationState $taken): void
    {
        $held = $this->bring($this->worker(), $left);
        $this->now = 130;
        $worker = $this->worker();
        $next = $worker->takeOver($held);

        self::assertSame($taken, $next?->state);
        self::assertSame([$held->revision + 1, $held->fence + 1], [$next->revision, $next->fence]);
        self::assertEquals($next, $worker->load('acme', 'inv-1'));
    }

    /** @return iterable<string, array{InvocationState, InvocationState}> */
    public static function left(): iterable
    {
        yield 'proposed: not sent' => [InvocationState::Proposed, InvocationState::CancelledLocal];
        yield 'authorized: not sent' => [InvocationState::Authorized, InvocationState::CancelledLocal];
        yield 'running: nobody knows' => [InvocationState::Running, InvocationState::Unknown];
        yield 'unknown: still nobody knows' => [InvocationState::Unknown, InvocationState::Unknown];
    }

    #[Test]
    #[Group('fail-closed')]
    public function nobodyTakesOverBeforeTheLeaseEnds(): void
    {
        $held = $this->bring($this->worker(), InvocationState::Running);
        $this->now = 129;
        self::assertNull($this->worker()->takeOver($held));

        $this->now = 130;
        self::assertNotNull($this->worker()->takeOver($held));
        self::assertNull($this->worker()->takeOver($held));
    }

    #[Test]
    public function eachWriteOfTheHolderRenewsItsLease(): void
    {
        $holder = $this->worker();
        $proposed = $this->bring($holder, InvocationState::Proposed);
        $this->now = 125;
        $authorized = $holder->commit($proposed, InvocationObservation::AuthorizationVerified);
        self::assertNotNull($authorized);
        $this->now = 150;
        $running = $holder->claim($authorized)?->running;
        self::assertNotNull($running);
        $this->now = 179;
        self::assertNull($this->worker()->takeOver($running));

        $this->now = 180;
        self::assertNotNull($this->worker()->takeOver($running));
    }

    #[Test]
    public function aWorkerThatTookOverHoldsTheInvocationForALease(): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        $this->now = 130;
        $taken = $this->worker()->takeOver($unknown);
        self::assertNotNull($taken);
        $this->now = 159;
        self::assertNull($this->worker()->takeOver($taken));

        $this->now = 160;
        self::assertSame(3, $this->worker()->takeOver($taken)?->fence);
    }

    #[Test]
    public function anEndKeepsTheReferenceThatProvesIt(): void
    {
        $worker = $this->worker();
        $running = $this->bring($worker, InvocationState::Running);
        $ended = $worker->commit($running, InvocationObservation::CompletionVerified, 'ledger-entry-77');

        self::assertSame('ledger-entry-77', $ended?->reference);
        self::assertEquals($ended, $this->worker()->load('acme', 'inv-1'));
    }

    #[Test]
    public function eachStateKeepsTheTimeWhenItWasReached(): void
    {
        $worker = $this->worker();
        $proposed = $this->bring($worker, InvocationState::Proposed);
        $this->now = 101;
        $authorized = $worker->commit($proposed, InvocationObservation::AuthorizationVerified) ?? $proposed;
        $this->now = 102;
        $running = $worker->claim($authorized)->running ?? $authorized;
        $this->now = 103;
        $unknown = $worker->commit($running, InvocationObservation::OutcomeUncertain) ?? $running;
        self::assertEquals([100, 101, 102, 103, null], $this->times());

        $this->now = 140;
        $taken = $this->worker()->takeOver($unknown) ?? $unknown;
        self::assertEquals([100, 101, 102, 103, null], $this->times());

        $evidence = ReconciliationRecord::resolve(InvocationObservation::ReconciledSuccess, 'receipt-981');
        self::assertNotNull($evidence);
        $this->now = 141;
        self::assertSame(PersistenceOutcome::Saved, $worker->reconcile($taken, $evidence));
        self::assertEquals([100, 101, 102, 103, 141], $this->times());
    }

    #[Test]
    #[DataProvider('finalStates')]
    public function everyEndHasATime(InvocationState $final): void
    {
        $this->bring($this->worker(), $final);

        [$proposed, , , , $ended] = $this->times();
        self::assertEquals([100, 100], [$proposed, $ended]);
    }

    #[Test]
    public function aRowIsEitherHeldOrEnded(): void
    {
        $this->bring($this->worker(), InvocationState::Running);
        $admin = $this->db->open();
        foreach (['ended_at = 100', 'lease_until = NULL'] as $half) {
            try {
                $admin->executeStatement("UPDATE kc_ai_agent_checkpoint SET {$half}");
                self::fail("The database accepted {$half} alone.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame(1, $admin->executeStatement('UPDATE kc_ai_agent_checkpoint SET ended_at = 100, lease_until = NULL'));
    }

    /** @return list<float|int|null> the seconds at which the only invocation was proposed, authorized, running, unknown and ended */
    private function times(): array
    {
        $row = $this->db->open()->executeQuery('SELECT proposed_at, authorized_at, running_at, unknown_at, ended_at FROM kc_ai_agent_checkpoint')->fetchNumeric();
        self::assertIsArray($row);
        $seconds = [];
        foreach ($row as $micros) {
            self::assertTrue($micros === null || \is_int($micros));
            $seconds[] = $micros === null ? null : $micros / 1_000_000;
        }

        return $seconds;
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('finalStates')]
    public function aFinalStateNeverChanges(InvocationState $final): void
    {
        $worker = $this->worker();
        $held = $this->bring($worker, $final);
        $evidence = ReconciliationRecord::resolve(InvocationObservation::ReconciledSuccess, 'receipt-981');
        self::assertNotNull($evidence);
        $this->now = 1_000_000;

        self::assertNull($worker->takeOver($held));
        self::assertNull($worker->claim($held));
        foreach (InvocationObservation::cases() as $fact) {
            self::assertNull($worker->commit($held, $fact));
        }
        self::assertSame(PersistenceOutcome::Conflict, $worker->reconcile($held, $evidence));
        self::assertEquals($held, $worker->load('acme', 'inv-1'));
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('writes')]
    public function anOpenTransactionIsRefused(InvocationState $state, Closure $write): void
    {
        $held = $this->bring($this->worker(), $state);
        $this->now = 130;
        $connection = $this->db->open();
        $worker = new DatabaseCheckpoints(
            writer: $connection,
            limits: new InvocationLimits(),
            now: fn(): DateTimeImmutable => new DateTimeImmutable('@' . $this->now),
        );
        $connection->beginTransaction();

        try {
            $write($worker, $held);
            self::fail('A store writes nothing inside the transaction of somebody else.');
        } catch (OpenTransactionException) {
            $connection->commit();
        }
        self::assertEquals($held, $this->worker()->load('acme', 'inv-1'));
        self::assertEquals(1, $this->db->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_agent_checkpoint')->fetchOne());
    }

    /** @return iterable<string, array{InvocationState, Closure(DatabaseCheckpoints, InvocationCheckpoint): mixed}> */
    public static function writes(): iterable
    {
        $evidence = ReconciliationRecord::resolve(InvocationObservation::ReconciledSuccess, 'receipt-981');
        self::assertNotNull($evidence);

        yield 'register' => [InvocationState::Proposed, static fn(DatabaseCheckpoints $store): mixed => $store->register((new Proposal(invocation: 'inv-2', key: 'pay-invoice-42-0002', attempt: 'attempt-2'))->checkpoint())];
        yield 'commit' => [InvocationState::Proposed, static fn(DatabaseCheckpoints $store, InvocationCheckpoint $held): mixed => $store->commit($held, InvocationObservation::AuthorizationVerified)];
        yield 'claim' => [InvocationState::Authorized, static fn(DatabaseCheckpoints $store, InvocationCheckpoint $held): mixed => $store->claim($held)];
        yield 'take over' => [InvocationState::Running, static fn(DatabaseCheckpoints $store, InvocationCheckpoint $held): mixed => $store->takeOver($held)];
        yield 'reconcile' => [InvocationState::Unknown, static fn(DatabaseCheckpoints $store, InvocationCheckpoint $held): mixed => $store->reconcile($held, $evidence)];
    }

    #[Test]
    #[Group('fail-closed')]
    public function aDatabaseThatFailsIsNotAnAnswer(): void
    {
        $worker = $this->worker();
        $authorized = $this->bring($worker, InvocationState::Authorized);
        $admin = $this->db->open();
        $admin->executeStatement('ALTER TABLE kc_ai_agent_checkpoint RENAME TO away');

        foreach ([
            static fn(): mixed => $worker->register((new Proposal(invocation: 'inv-2'))->checkpoint()),
            static fn(): mixed => $worker->commit($authorized, InvocationObservation::DispatchProvenAbsent),
            static fn(): mixed => $worker->claim($authorized),
            static fn(): mixed => $worker->takeOver($authorized),
        ] as $write) {
            try {
                $write();
                self::fail('A statement that failed does not look like an answer.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $admin->executeStatement('ALTER TABLE away RENAME TO kc_ai_agent_checkpoint');
        self::assertEquals($authorized, $this->worker()->load('acme', 'inv-1'));
    }
}
