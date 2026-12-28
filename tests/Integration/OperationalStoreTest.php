<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use DateTimeImmutable;
use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Integration\Database\DatabaseLease;
use KaririCode\AI\Agent\Integration\Database\DatabaseOutboxClaim;
use KaririCode\AI\Agent\Integration\Database\DatabaseReceipts;
use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
use KaririCode\AI\Agent\Invocation\AuthorizationPolicy;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Invocation\InvocationRecheck;
use KaririCode\AI\Agent\Invocation\PreDispatchDecision;
use KaririCode\AI\Agent\Invocation\PreDispatchGate;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\CheckpointRecord;
use KaririCode\AI\Agent\Persistence\OutboxRecord;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Persistence\ReconciliationAuthority;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use KaririCode\AI\Agent\Persistence\VerifiedResolution;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\CheckpointFixture;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofConnection;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Exception\QueryException;
use PHPUnit\Framework\TestCase;

final class OperationalStoreTest extends TestCase
{
    private int $tick = 100;
    private ProofConnection $db;
    private Connection $writer;
    private CheckpointFixture $fixture;
    private InvocationCheckpoint $initial;
    private DatabaseCheckpoints $store;

    protected function setUp(): void
    {
        $this->db = ProofConnection::sqlite();
        $this->writer = $this->db->open();
        $schema = file_get_contents(__DIR__ . '/../../resources/database/agent.sql');
        self::assertIsString($schema);
        $this->writer->executeStatement($schema);
        $this->fixture = new CheckpointFixture();
        $this->initial = $this->fixture->record();
        $this->store = new DatabaseCheckpoints($this->writer, fn(): InvocationCheckpoint => $this->initial);
    }

    protected function tearDown(): void
    {
        $this->db->remove();
    }

    public function testReceiptChannelsSurviveRestart(): void
    {
        $binding = $this->initial->binding;
        $hash = $binding->requestHash;
        $receipts = new DatabaseReceipts($this->writer);
        self::assertSame(PersistenceOutcome::Denied, $receipts->record('', 'm', $hash));
        self::assertSame(PersistenceOutcome::Denied, $receipts->record('tenant-a', 'm', 'bad'));
        self::assertSame(PersistenceOutcome::Inserted, $receipts->record('tenant-a', 'm', $hash));
        self::assertTrue($receipts->claim($binding, 'm'));
        $fresh = new DatabaseReceipts($this->db->open());
        self::assertFalse($fresh->claim($binding, 'm'));
        self::assertSame(PersistenceOutcome::Replayed, $fresh->record('tenant-a', 'm', $hash));
        self::assertSame(PersistenceOutcome::Conflict, $fresh->record('tenant-a', 'm', str_repeat('b', 64)));
        self::assertSame(PersistenceOutcome::Inserted, $fresh->record('tenant-b', 'm', $hash));
        $this->writer->beginTransaction();
        self::assertFalse($receipts->claim($binding, 'other'));
        self::assertSame(PersistenceOutcome::Denied, $this->store->register($this->initial, 1));
        $this->writer->rollBack();
        $this->writer->executeStatement('DROP TABLE kc_ai_agent_receipt');
        self::assertSame(PersistenceOutcome::Unconfirmed, $receipts->record('tenant-a', 'm', $hash));
        $this->expectException(QueryException::class);
        $receipts->claim($binding, 'x');
    }

    public function testRegistrationAndTrustedRecovery(): void
    {
        self::assertSame(PersistenceOutcome::Denied, $this->store->register($this->initial, 0));
        self::assertSame(PersistenceOutcome::Inserted, $this->store->register($this->initial, 1));
        self::assertSame(PersistenceOutcome::Replayed, $this->store->register($this->initial, 2));
        self::assertSame(PersistenceOutcome::Conflict, $this->store->register($this->fixture->record('other'), 2));
        self::assertSame(PersistenceOutcome::Conflict, $this->store->register($this->fixture->record(key: 'other'), 2));
        self::assertNull($this->store->load('other', 'inv-1'));
        self::assertEquals(new CheckpointRecord($this->initial, 1), $this->store->load('tenant-a', 'inv-1'));
        $this->initial = $this->fixture->record(digest: str_repeat('f', 64));
        $this->expectException(QueryException::class);
        $this->store->load('tenant-a', 'inv-1');
    }

    public function testStaleAndMismatchedIntentNeverEnterOutbox(): void
    {
        $authorized = $this->fixture->transition($this->initial, InvocationObservation::AuthorizationVerified);
        $running = $this->fixture->transition($authorized, InvocationObservation::DispatchIntentCommitted);
        self::assertSame(PersistenceOutcome::Inserted, $this->store->register($this->initial, 1));
        self::assertSame(PersistenceOutcome::Saved, $this->store->commitTransition(new CheckpointRecord($authorized, 8), $this->initial->revision));
        $intent = new OutboxRecord(tenantId: 'tenant-b', invocationId: 'inv-1', attemptId: 'attempt-inv-1', requestHash: $running->binding->requestHash, dispatchRevision: 2, status: 'pending');
        self::assertSame(PersistenceOutcome::Denied, $this->store->commitTransition(next: new CheckpointRecord($running, 8), expectedRevision: $authorized->revision, outbox: $intent));
        $correct = new OutboxRecord(tenantId: 'tenant-a', invocationId: 'inv-1', attemptId: 'attempt-inv-1', requestHash: $running->binding->requestHash, dispatchRevision: 2, status: 'pending');
        self::assertSame(PersistenceOutcome::Conflict, $this->store->commitTransition(next: new CheckpointRecord($running, 7), expectedRevision: $authorized->revision, outbox: $correct));
        self::assertSame([], $this->writer->executeQuery('SELECT status FROM kc_ai_agent_outbox')->fetchFirstColumn());
        self::assertEquals(new CheckpointRecord($authorized, 8), $this->store->load('tenant-a', 'inv-1'));
    }

    public function testFencingRollbackAndUncertainOutcome(): void
    {
        $zero = $this->initial->revision;
        $authorized = $this->fixture->transition($this->initial, InvocationObservation::AuthorizationVerified);
        $running = $this->fixture->transition($authorized, InvocationObservation::DispatchIntentCommitted);
        $record = new CheckpointRecord($running, 3);
        $intent = new OutboxRecord(tenantId: 'tenant-a', invocationId: 'inv-1', attemptId: 'attempt-inv-1', requestHash: $running->binding->requestHash, dispatchRevision: 2, status: 'pending');
        self::assertSame(PersistenceOutcome::Inserted, $this->store->register($this->initial, 2));
        self::assertSame(PersistenceOutcome::Conflict, $this->store->commitTransition(new CheckpointRecord($authorized, 1), $zero));
        self::assertSame(PersistenceOutcome::Saved, $this->store->commitTransition(new CheckpointRecord($authorized, 3), $zero));
        self::assertSame(PersistenceOutcome::Conflict, $this->store->commitTransition(new CheckpointRecord($authorized, 4), $zero));
        self::assertSame(PersistenceOutcome::Denied, $this->store->commitTransition($record, $authorized->revision));
        self::assertSame(PersistenceOutcome::Conflict, $this->store->commitTransition(next: $record, expectedRevision: $zero, outbox: $intent));
        $this->writer->executeStatement("CREATE TRIGGER interrupt BEFORE INSERT ON kc_ai_agent_outbox BEGIN SELECT RAISE(ABORT, 'stop'); END");
        self::assertSame(PersistenceOutcome::Unconfirmed, $this->store->commitTransition(next: $record, expectedRevision: $authorized->revision, outbox: $intent));
        self::assertEquals(new CheckpointRecord($authorized, 3), $this->store->load('tenant-a', 'inv-1'));
        $this->writer->executeStatement('DROP TRIGGER interrupt');
        self::assertSame(PersistenceOutcome::Saved, $this->store->commitTransition(next: $record, expectedRevision: $authorized->revision, outbox: $intent));
        $fresh = new DatabaseCheckpoints($this->db->open(), fn(): InvocationCheckpoint => $this->initial);
        self::assertEquals($record, $fresh->load('tenant-a', 'inv-1'));
        self::assertSame([['pending', 2, 3]], $this->writer->executeQuery('SELECT status, dispatch_revision, fence FROM kc_ai_agent_outbox')->fetchAllNumeric());
        $unknown = $this->fixture->transition($running, InvocationObservation::OutcomeUncertain);
        self::assertSame(PersistenceOutcome::Saved, $fresh->commitTransition(new CheckpointRecord($unknown, 4), $running->revision));
        $failed = $this->fixture->transition($unknown, InvocationObservation::ReconciledAbsence);
        self::assertSame(PersistenceOutcome::Denied, $fresh->commitTransition(new CheckpointRecord($failed, 4), $unknown->revision));
    }

    private function worker(string $id): DatabaseLease
    {
        $lease = DatabaseLease::forWorker(worker: $id, seconds: 10, clock: fn(): int => $this->tick);
        self::assertNotNull($lease);

        return $lease;
    }

    private function managed(DatabaseLease $lease): DatabaseCheckpoints
    {
        return new DatabaseCheckpoints(writer: $this->writer, original: fn(): InvocationCheckpoint => $this->initial, lease: $lease);
    }

    public function testLeaseBoundariesAndMonotonicTakeover(): void
    {
        $a = $this->worker('a');
        $b = $this->worker('b');
        $first = $this->managed($a);
        $second = $this->managed($b);
        $current = new CheckpointRecord($this->initial, 1);
        $authorized = $this->fixture->transition($this->initial, InvocationObservation::AuthorizationVerified);
        $next = new CheckpointRecord($authorized, 1);
        $revision = $this->initial->revision;
        self::assertSame(PersistenceOutcome::Inserted, $first->register($this->initial, 1));
        self::assertSame(PersistenceOutcome::Conflict, $this->store->commitTransition($next, $revision));
        self::assertSame(PersistenceOutcome::Conflict, $second->commitTransition($next, $revision));
        self::assertSame(PersistenceOutcome::Conflict, $first->commitTransition(new CheckpointRecord($authorized, 2), $revision));
        $this->tick = 109;
        self::assertSame(PersistenceOutcome::Conflict, $b->renew($this->writer, $current));
        self::assertSame(PersistenceOutcome::Saved, $a->renew($this->writer, $current));
        $this->tick = 110;
        self::assertSame(PersistenceOutcome::Conflict, $b->takeOver($this->writer, $current));
        $this->tick = 119;
        self::assertSame(PersistenceOutcome::Conflict, $a->renew($this->writer, $current));
        self::assertSame(PersistenceOutcome::Conflict, $first->commitTransition($next, $revision));
        self::assertSame(PersistenceOutcome::Saved, $b->takeOver($this->writer, $current));
        self::assertSame(PersistenceOutcome::Conflict, $a->takeOver($this->writer, $current));
        self::assertSame(PersistenceOutcome::Conflict, $first->commitTransition(new CheckpointRecord($authorized, 2), $revision));
        self::assertSame(PersistenceOutcome::Saved, $second->commitTransition(new CheckpointRecord($authorized, 2), $revision));
        self::assertEquals(new CheckpointRecord($authorized, 2), $second->load('tenant-a', 'inv-1'));
    }

    public function testRunningLeaseTransferIsAtomicAndDoesNotReopenClaims(): void
    {
        $a = $this->worker('a');
        $b = $this->worker('b');
        $this->store = $this->managed($a);
        $record = $this->running(1);
        $binding = $record->checkpoint->binding;
        $key = $record->checkpoint->identity->attemptId;
        $claim = new DatabaseOutboxClaim(writer: $this->writer, running: $record, lease: $a);
        self::assertFalse((new DatabaseOutboxClaim($this->writer, $record))->claim($binding, $key));
        $this->tick = 110;
        self::assertFalse($claim->claim($binding, $key));
        $this->writer->executeStatement("CREATE TRIGGER interrupt BEFORE UPDATE ON kc_ai_agent_outbox BEGIN SELECT RAISE(ABORT, 'stop'); END");
        self::assertSame(PersistenceOutcome::Unconfirmed, $b->takeOver($this->writer, $record));
        self::assertEquals($record, $this->store->load('tenant-a', 'inv-1'));
        $this->writer->executeStatement('DROP TRIGGER interrupt');
        self::assertSame(PersistenceOutcome::Saved, $b->takeOver($this->writer, $record));
        self::assertFalse($claim->claim($binding, $key));
        $second = new CheckpointRecord($record->checkpoint, 2);
        self::assertTrue((new DatabaseOutboxClaim(writer: $this->writer, running: $second, lease: $b))->claim($binding, $key));
        $this->tick = 120;
        self::assertSame(PersistenceOutcome::Saved, $a->takeOver($this->writer, $second));
        $third = new CheckpointRecord($record->checkpoint, 3);
        self::assertFalse((new DatabaseOutboxClaim(writer: $this->writer, running: $third, lease: $a))->claim($binding, $key));
        self::assertSame([['claimed', 3]], $this->writer->executeQuery('SELECT status, fence FROM kc_ai_agent_outbox')->fetchAllNumeric());
    }

    public function testLeaseExpiringDuringClaimNeverGrantsDispatch(): void
    {
        $this->store = $this->managed($this->worker('a'));
        $running = $this->running(1);
        $clock = function (): int {
            $now = $this->tick;
            $this->tick = 110;

            return $now;
        };
        $lease = DatabaseLease::forWorker(worker: 'a', seconds: 10, clock: $clock);
        self::assertNotNull($lease);
        $claim = new DatabaseOutboxClaim(writer: $this->writer, running: $running, lease: $lease);
        self::assertFalse($claim->claim($running->checkpoint->binding, $running->checkpoint->identity->attemptId));
        self::assertSame(['claimed'], $this->writer->executeQuery('SELECT status FROM kc_ai_agent_outbox')->fetchFirstColumn());
    }

    public function testInvalidLeaseAndExhaustionCannotGrantOwnership(): void
    {
        self::assertNull(DatabaseLease::forWorker(worker: '', seconds: 10, clock: fn(): int => $this->tick));
        self::assertNull(DatabaseLease::forWorker(worker: 'a', seconds: 0, clock: fn(): int => $this->tick));
        $a = $this->worker('a');
        $store = $this->managed($a);
        $this->tick = PHP_INT_MAX;
        self::assertSame(PersistenceOutcome::Unconfirmed, $store->register($this->initial, 1));
        self::assertNull($store->load('tenant-a', 'inv-1'));
        $this->tick = 100;
        self::assertSame(PersistenceOutcome::Inserted, $store->register($this->initial, PHP_INT_MAX));
        $this->tick = 110;
        self::assertSame(PersistenceOutcome::Denied, $a->takeOver($this->writer, new CheckpointRecord($this->initial, PHP_INT_MAX)));
    }

    private function running(?int $token = null): CheckpointRecord
    {
        $authorized = $this->fixture->transition($this->initial, InvocationObservation::AuthorizationVerified);
        $running = $this->fixture->transition($authorized, InvocationObservation::DispatchIntentCommitted);
        $record = new CheckpointRecord($running, $token ?? 3);
        $intent = new OutboxRecord(tenantId: 'tenant-a', invocationId: 'inv-1', attemptId: 'attempt-inv-1', requestHash: $running->binding->requestHash, dispatchRevision: 2, status: 'pending');
        self::assertSame(PersistenceOutcome::Inserted, $this->store->register($this->initial, 1));
        self::assertSame(PersistenceOutcome::Saved, $this->store->commitTransition(new CheckpointRecord($authorized, $token ?? 2), $this->initial->revision));
        self::assertSame(PersistenceOutcome::Saved, $this->store->commitTransition(next: $record, expectedRevision: $authorized->revision, outbox: $intent));

        return $record;
    }

    private function uncertain(CheckpointRecord $running): CheckpointRecord
    {
        $unknown = new CheckpointRecord($this->fixture->transition($running->checkpoint, InvocationObservation::OutcomeUncertain), 4);
        self::assertSame(PersistenceOutcome::Saved, $this->store->commitTransition($unknown, $running->checkpoint->revision));
        self::assertSame(['unknown'], $this->writer->executeQuery('SELECT status FROM kc_ai_agent_outbox')->fetchFirstColumn());

        return $unknown;
    }

    public function testRecoveryRechecksPolicyAndNeverRepeatsClaim(): void
    {
        $running = $this->running();
        $binding = $running->checkpoint->binding;
        $policy = new class implements AuthorizationPolicy {
            public bool $allowed = false;

            #[\Override]
            public function allows(AuthorizationBinding $binding, DateTimeImmutable $at): bool
            {
                return $this->allowed;
            }
        };
        $clock = fn(): DateTimeImmutable => $this->fixture->at;
        $recheck = new InvocationRecheck(context: $this->fixture->context, target: $binding->target, now: $clock);
        $claim = new DatabaseOutboxClaim($this->writer, $running);
        $gate = new PreDispatchGate(policy: $policy, claim: $claim, now: $clock);
        $attempt = $running->checkpoint->identity->attemptId;
        self::assertSame(PreDispatchDecision::PolicyDenied, $gate->authorize(binding: $binding, recheck: $recheck, attemptKey: $attempt));
        self::assertFalse($claim->claim($binding, 'other'));
        self::assertFalse((new DatabaseOutboxClaim($this->writer, new CheckpointRecord($running->checkpoint, 2)))->claim($binding, $attempt));
        self::assertSame(['pending'], $this->writer->executeQuery('SELECT status FROM kc_ai_agent_outbox')->fetchFirstColumn());
        $policy->allowed = true;
        self::assertSame(PreDispatchDecision::Authorized, $gate->authorize(binding: $binding, recheck: $recheck, attemptKey: $attempt));
        self::assertFalse($this->writer->isTransactionActive());
        self::assertSame(['claimed'], $this->writer->executeQuery('SELECT status FROM kc_ai_agent_outbox')->fetchFirstColumn());
        self::assertFalse((new DatabaseOutboxClaim($this->db->open(), $running))->claim($binding, $attempt));
        $this->uncertain($running);
        self::assertFalse($claim->claim($binding, $attempt));
    }

    public function testClaimAndReceiptRollBackTogether(): void
    {
        $running = $this->running();
        $claim = new DatabaseOutboxClaim($this->writer, $running);
        $this->writer->executeStatement("CREATE TRIGGER interrupt BEFORE INSERT ON kc_ai_agent_receipt BEGIN SELECT RAISE(ABORT, 'stop'); END");
        $this->expectException(QueryException::class);
        try {
            $claim->claim($running->checkpoint->binding, $running->checkpoint->identity->attemptId);
        } finally {
            self::assertSame(['pending'], $this->writer->executeQuery('SELECT status FROM kc_ai_agent_outbox')->fetchFirstColumn());
        }
    }

    public function testResolutionRequiresExactIndependentEvidence(): void
    {
        $unknown = $this->uncertain($this->running());
        $authority = new FixtureResolution();
        $store = new DatabaseCheckpoints(writer: $this->writer, original: fn(): InvocationCheckpoint => $this->initial, authority: $authority);
        self::assertSame(PersistenceOutcome::Denied, $this->store->reconcile(tenantId: 'tenant-a', invocationId: 'inv-1', fence: 5));
        self::assertSame(PersistenceOutcome::Conflict, $store->reconcile(tenantId: 'tenant-a', invocationId: 'inv-1', fence: 3));
        self::assertSame(PersistenceOutcome::Conflict, $store->reconcile(tenantId: 'tenant-b', invocationId: 'inv-1', fence: 5));
        self::assertSame(PersistenceOutcome::Denied, $store->reconcile(tenantId: 'tenant-a', invocationId: 'inv-1', fence: 5));
        $proof = ReconciliationRecord::resolve(InvocationObservation::ReconciledSuccess, 'receipt-42');
        self::assertNotNull($proof);
        $foreign = $this->fixture->record('inv-2')->restore(InvocationState::Unknown, $unknown->checkpoint->revision);
        self::assertNotNull($foreign);
        $authority->answer = new VerifiedResolution(new CheckpointRecord($foreign, 4), $proof);
        self::assertSame(PersistenceOutcome::Denied, $store->reconcile(tenantId: 'tenant-a', invocationId: 'inv-1', fence: 5));
        $authority->answer = new VerifiedResolution(new CheckpointRecord($unknown->checkpoint, 3), $proof);
        self::assertSame(PersistenceOutcome::Denied, $store->reconcile(tenantId: 'tenant-a', invocationId: 'inv-1', fence: 5));
        $authority->answer = new VerifiedResolution($unknown, $proof);
        $this->writer->executeStatement("CREATE TRIGGER interrupt BEFORE INSERT ON kc_ai_agent_resolution BEGIN SELECT RAISE(ABORT, 'stop'); END");
        self::assertSame(PersistenceOutcome::Unconfirmed, $store->reconcile(tenantId: 'tenant-a', invocationId: 'inv-1', fence: 5));
        self::assertEquals($unknown, $store->load('tenant-a', 'inv-1'));
        self::assertSame(['unknown'], $this->writer->executeQuery('SELECT status FROM kc_ai_agent_outbox')->fetchFirstColumn());
        $this->writer->executeStatement('DROP TRIGGER interrupt');
        self::assertSame(PersistenceOutcome::Saved, $store->reconcile(tenantId: 'tenant-a', invocationId: 'inv-1', fence: 5));
        self::assertSame(PersistenceOutcome::Conflict, $store->reconcile(tenantId: 'tenant-a', invocationId: 'inv-1', fence: 6));
        self::assertSame(InvocationState::Succeeded, $store->load('tenant-a', 'inv-1')?->checkpoint->state);
        self::assertSame([['receipt-42', 'succeeded', 4, 5]], $this->writer->executeQuery('SELECT evidence_ref, resolved_phase, revision, fence FROM kc_ai_agent_resolution')->fetchAllNumeric());
        self::assertSame(['closed'], $this->writer->executeQuery('SELECT status FROM kc_ai_agent_outbox')->fetchFirstColumn());
    }

    public function testConfirmedAbsenceIsDistinctFromMissingEvidence(): void
    {
        $unknown = $this->uncertain($this->running());
        $authority = new FixtureResolution();
        $proof = ReconciliationRecord::resolve(InvocationObservation::ReconciledAbsence, 'absence-42');
        self::assertNotNull($proof);
        $authority->answer = new VerifiedResolution($unknown, $proof);
        $store = new DatabaseCheckpoints(writer: $this->writer, original: fn(): InvocationCheckpoint => $this->initial, authority: $authority);
        self::assertSame(PersistenceOutcome::Saved, $store->reconcile(tenantId: 'tenant-a', invocationId: 'inv-1', fence: 4));
        self::assertSame(InvocationState::Failed, $store->load('tenant-a', 'inv-1')?->checkpoint->state);
        self::assertNull(ReconciliationRecord::resolve(InvocationObservation::ReconciledAbsence, str_repeat('a', 256)));
        self::assertNull(ReconciliationRecord::resolve(InvocationObservation::ReconciledAbsence, "a\0b"));
    }
}

final class FixtureResolution implements ReconciliationAuthority
{
    public ?VerifiedResolution $answer = null;

    #[\Override]
    public function lookup(CheckpointRecord $unknown): ?VerifiedResolution
    {
        return $this->answer;
    }
}
