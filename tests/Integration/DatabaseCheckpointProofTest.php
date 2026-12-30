<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\InvocationRevision;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\CheckpointFixture;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\DatabaseCheckpointProofStore;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofOutcome;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofSchema;
use KaririCode\AI\Agent\Tests\Support\SyntheticIdentity;
use KaririCode\Contract\Security\Identity;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DatabaseCheckpointProofTest extends TestCase
{
    private Connection $database;
    private CheckpointFixture $fixture;
    private DatabaseCheckpointProofStore $store;

    #[\Override]
    protected function setUp(): void
    {
        $this->database = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
        $this->database->executeStatement('PRAGMA foreign_keys = ON');
        ProofSchema::install($this->database);
        $this->fixture = new CheckpointFixture();
        $this->store = new DatabaseCheckpointProofStore($this->database, $this->fixture->context);
    }

    #[Test]
    #[Group('fail-closed')]
    public function tenantScopedKeyCannotBindAnotherRequestOrInvocationKey(): void
    {
        $at = $this->fixture->at;
        $original = $this->fixture->record();
        self::assertSame(ProofOutcome::Inserted, $this->store->register($original, $at));
        self::assertSame(ProofOutcome::Replayed, $this->store->register($this->fixture->record(invocation: 'another'), $at));
        self::assertSame(ProofOutcome::Conflict, $this->store->register($this->fixture->record(invocation: 'another', digest: str_repeat('b', 64)), $at));
        self::assertSame(ProofOutcome::Conflict, $this->store->register($this->fixture->record(key: 'other'), $at));
        $second = new CheckpointFixture(tenant: 'tenant-b');
        $otherStore = new DatabaseCheckpointProofStore($this->database, $second->context);
        self::assertSame(ProofOutcome::Inserted, $otherStore->register($second->record(), $at));
        self::assertSame(2, $this->database->executeQuery('SELECT COUNT(*) FROM kc_ai_checkpoint_proof')->fetchOne());
        self::assertSame(['inv-1', 'inv-1'], $this->database->executeQuery('SELECT invocation_id FROM kc_ai_checkpoint_proof ORDER BY tenant_id')->fetchFirstColumn());
    }

    #[Test]
    #[Group('fail-closed')]
    public function staleSnapshotCannotOverwriteACommittedTransition(): void
    {
        $at = $this->fixture->at;
        $record = $this->fixture->record();
        self::assertSame(ProofOutcome::Inserted, $this->store->register($record, $at));
        self::assertSame(ProofOutcome::Saved, $this->store->compareAndSwap(
            checkpoint: $record,
            expected: $record->revision,
            observation: InvocationObservation::AuthorizationVerified,
            at: $at,
        ));
        self::assertSame(ProofOutcome::Conflict, $this->store->compareAndSwap(
            checkpoint: $record,
            expected: $record->revision,
            observation: InvocationObservation::AuthorizationOrApprovalDenied,
            at: $at,
        ));
        self::assertSame(['authorized', 1], $this->persistedState());
        $next = $this->fixture->transition($record, InvocationObservation::AuthorizationVerified);
        self::assertSame(ProofOutcome::Conflict, $this->store->compareAndSwap(
            checkpoint: $next,
            expected: InvocationRevision::initial(),
            observation: InvocationObservation::DispatchIntentCommitted,
            at: $at,
        ));
        self::assertSame(['authorized', 1], $this->persistedState());
    }

    #[Test]
    #[Group('fail-closed')]
    public function changedOrExpiredContextCannotTouchTheCheckpoint(): void
    {
        $at = $this->fixture->at;
        $record = $this->fixture->record();
        $this->fixture->context->store(Identity::class, new SyntheticIdentity('actor-a', 'tenant-b'));
        self::assertSame(ProofOutcome::Denied, $this->store->register($record, $at));
        $this->fixture->context->store(Identity::class, new SyntheticIdentity('actor-a', 'tenant-a'));
        self::assertSame(ProofOutcome::Inserted, $this->store->register($record, $at));
        $this->fixture->context->store(Identity::class, new SyntheticIdentity('actor-b', 'tenant-a'));
        self::assertSame(ProofOutcome::Denied, $this->store->compareAndSwap(
            checkpoint: $record,
            expected: $record->revision,
            observation: InvocationObservation::AuthorizationVerified,
            at: $at,
        ));
        $this->fixture->context->store(Identity::class, new SyntheticIdentity('actor-a', 'tenant-a'));
        self::assertSame(ProofOutcome::Denied, $this->store->compareAndSwap(
            checkpoint: $record,
            expected: $record->revision,
            observation: InvocationObservation::AuthorizationVerified,
            at: new DateTimeImmutable('@100'),
        ));
        self::assertSame(['proposed', 0], $this->persistedState());
    }

    #[Test]
    #[Group('fail-closed')]
    public function unknownCannotRestartAndTerminalOutcomeIsAbsorbing(): void
    {
        $record = $this->fixture->record();
        self::assertSame(ProofOutcome::Inserted, $this->store->register($record, $this->fixture->at));

        foreach ([InvocationObservation::AuthorizationVerified, InvocationObservation::DispatchIntentCommitted, InvocationObservation::OutcomeUncertain] as $fact) {
            self::assertSame(ProofOutcome::Saved, $this->store->compareAndSwap(
                checkpoint: $record,
                expected: $record->revision,
                observation: $fact,
                at: $this->fixture->at,
            ));
            $record = $this->fixture->transition($record, $fact);
        }

        foreach ([InvocationObservation::AuthorizationVerified, InvocationObservation::DispatchIntentCommitted, InvocationObservation::CompletionVerified] as $fact) {
            self::assertSame(ProofOutcome::Denied, $this->store->compareAndSwap(
                checkpoint: $record,
                expected: $record->revision,
                observation: $fact,
                at: $this->fixture->at,
            ));
        }

        self::assertSame(['unknown', 3], $this->persistedState());
        self::assertSame(ProofOutcome::Saved, $this->store->compareAndSwap(
            checkpoint: $record,
            expected: $record->revision,
            observation: InvocationObservation::ReconciledSuccess,
            at: $this->fixture->at,
        ));
        $terminal = $this->fixture->transition($record, InvocationObservation::ReconciledSuccess);
        self::assertSame(ProofOutcome::Denied, $this->store->compareAndSwap(
            checkpoint: $terminal,
            expected: $terminal->revision,
            observation: InvocationObservation::OutcomeUncertain,
            at: $this->fixture->at,
        ));
        self::assertSame(['succeeded', 4], $this->persistedState());
    }

    #[Test]
    #[Group('fail-closed')]
    public function nestedTransactionDoesNotIssueACommitVerdict(): void
    {
        $record = $this->fixture->record();
        $this->database->beginTransaction();
        self::assertSame(ProofOutcome::Denied, $this->store->register($record, $this->fixture->at));
        self::assertSame(ProofOutcome::Denied, $this->store->compareAndSwap(
            checkpoint: $record,
            expected: $record->revision,
            observation: InvocationObservation::AuthorizationVerified,
            at: $this->fixture->at,
        ));
        self::assertTrue($this->database->isTransactionActive());
        $this->database->rollBack();
        self::assertSame(0, $this->database->executeQuery('SELECT COUNT(*) FROM kc_ai_checkpoint_proof')->fetchOne());
    }

    #[Test]
    #[Group('fail-closed')]
    public function failureDoesNotReportSavedAndMalformedStoredIdentityConflicts(): void
    {
        $record = $this->fixture->record();
        $at = $this->fixture->at;
        self::assertSame(ProofOutcome::Inserted, $this->store->register($record, $at));
        $this->database->executeStatement("CREATE TRIGGER fail_checkpoint AFTER UPDATE ON kc_ai_checkpoint_proof BEGIN SELECT RAISE(ABORT, 'synthetic'); END");
        self::assertSame(ProofOutcome::Unconfirmed, $this->store->compareAndSwap(
            checkpoint: $record,
            expected: $record->revision,
            observation: InvocationObservation::AuthorizationVerified,
            at: $at,
        ));
        self::assertFalse($this->database->isTransactionActive());
        self::assertSame(['proposed', 0], $this->persistedState());
        $this->database->executeStatement('DROP TRIGGER fail_checkpoint');
        $this->database->executeStatement('UPDATE kc_ai_checkpoint_proof SET request_hash = ?', [str_repeat('b', 64)]);
        self::assertSame(ProofOutcome::Conflict, $this->store->compareAndSwap(
            checkpoint: $record,
            expected: $record->revision,
            observation: InvocationObservation::AuthorizationVerified,
            at: $at,
        ));
        self::assertSame(ProofOutcome::Conflict, $this->store->register($record, $at));
        self::assertSame(['proposed', 0], $this->persistedState());
    }

    /** @return array<int, mixed>|false */
    private function persistedState(): array|false
    {
        return $this->database->executeQuery('SELECT state, revision FROM kc_ai_checkpoint_proof WHERE tenant_id = ?', ['tenant-a'])->fetchNumeric();
    }
}
