<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Integration\Database\DatabaseReceipts;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Persistence\CheckpointRecord;
use KaririCode\AI\Agent\Persistence\OutboxRecord;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\CheckpointFixture;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofConnection;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Exception\QueryException;
use PHPUnit\Framework\TestCase;

final class OperationalStoreTest extends TestCase
{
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
}
