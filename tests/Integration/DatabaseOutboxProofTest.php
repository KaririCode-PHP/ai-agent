<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\CheckpointFixture;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\DatabaseCheckpointProofStore;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\DatabaseOutboxProofStore;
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

final class DatabaseOutboxProofTest extends TestCase
{
    private Connection $database;
    private CheckpointFixture $fixture;
    private DatabaseCheckpointProofStore $checkpoints;
    private DatabaseOutboxProofStore $outbox;

    #[\Override]
    protected function setUp(): void
    {
        $this->database = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
        $this->database->executeStatement('PRAGMA foreign_keys = ON');
        ProofSchema::install($this->database);
        $this->fixture = new CheckpointFixture();
        $this->checkpoints = new DatabaseCheckpointProofStore($this->database, $this->fixture->context);
        $this->outbox = new DatabaseOutboxProofStore($this->database, $this->fixture->context);
    }

    #[Test]
    #[Group('fail-closed')]
    public function failedOutboxInsertRollsBackTheRunningCheckpoint(): void
    {
        $authorized = $this->authorized();
        $this->database->executeStatement("CREATE TRIGGER abort_intent AFTER INSERT ON kc_ai_outbox_proof BEGIN SELECT RAISE(ABORT, 'synthetic'); END");
        self::assertSame(ProofOutcome::Unconfirmed, $this->enqueue($authorized));
        self::assertSame(['authorized', 1], $this->checkpointState());
        self::assertSame(0, $this->database->executeQuery('SELECT COUNT(*) FROM kc_ai_outbox_proof')->fetchOne());
        self::assertFalse($this->database->isTransactionActive());
        $this->database->executeStatement('DROP TRIGGER abort_intent');
        self::assertSame(ProofOutcome::Saved, $this->enqueue($authorized));
        self::assertSame(['running', 2], $this->checkpointState());
        self::assertSame('pending', $this->outboxStatus());
        self::assertSame(ProofOutcome::Conflict, $this->enqueue($authorized));
        self::assertSame(1, $this->database->executeQuery('SELECT COUNT(*) FROM kc_ai_outbox_proof')->fetchOne());
    }

    #[Test]
    public function oneCooperativeDeliveryAtomicallyCommitsInboxCounterAndAcknowledgement(): void
    {
        $running = $this->running();
        self::assertSame('pending', $this->outboxStatus());
        self::assertSame(ProofOutcome::Delivered, $this->outbox->deliver($running, $this->fixture->at));
        self::assertSame('acknowledged', $this->outboxStatus());
        self::assertSame(1, $this->inboxCount());
        self::assertSame(1, $this->effectCount());
        self::assertSame(ProofOutcome::Replayed, $this->outbox->deliver($running, $this->fixture->at));
        self::assertSame(1, $this->effectCount());
        // A durable cooperative receipt is not a verified invocation completion.
        self::assertSame(['running', 2], $this->checkpointState());
    }

    #[Test]
    #[Group('fail-closed')]
    public function failureAfterCounterDoesNotLeaveAnInboxOrAcknowledge(): void
    {
        $running = $this->running();
        $failure = static function (): void {
            throw new \LogicException('synthetic interruption before acknowledgement');
        };
        self::assertSame(ProofOutcome::Unconfirmed, $this->outbox->deliver(running: $running, at: $this->fixture->at, afterCounter: $failure));
        self::assertSame('pending', $this->outboxStatus());
        self::assertSame(0, $this->inboxCount());
        self::assertFalse($this->effectCount());
        self::assertFalse($this->database->isTransactionActive());
        self::assertSame(ProofOutcome::Delivered, $this->outbox->deliver($running, $this->fixture->at));
        self::assertSame(1, $this->effectCount());
    }

    #[Test]
    #[Group('fail-closed')]
    public function changedContextAndStoredIdentityCannotMaterializeACooperativeEffect(): void
    {
        $running = $this->running();
        $this->fixture->context->store(Identity::class, new SyntheticIdentity('actor-a', 'other-tenant'));
        self::assertSame(ProofOutcome::Denied, $this->outbox->deliver($running, $this->fixture->at));
        $this->fixture->context->store(Identity::class, new SyntheticIdentity('actor-a', 'tenant-a'));
        $this->database->executeStatement('UPDATE kc_ai_checkpoint_proof SET actor_id = ?', ['other-actor']);
        self::assertSame(ProofOutcome::Unconfirmed, $this->outbox->deliver($running, $this->fixture->at));
        self::assertSame('pending', $this->outboxStatus());
        self::assertSame(0, $this->inboxCount());
        self::assertFalse($this->effectCount());
    }

    #[Test]
    #[Group('fail-closed')]
    public function unknownCheckpointCannotBlindlyDeliverAnExistingPendingIntent(): void
    {
        $running = $this->running();
        self::assertSame(ProofOutcome::Saved, $this->checkpoints->compareAndSwap(
            checkpoint: $running,
            expected: $running->revision,
            observation: InvocationObservation::OutcomeUncertain,
            at: $this->fixture->at,
        ));
        self::assertSame(ProofOutcome::Unconfirmed, $this->outbox->deliver($running, $this->fixture->at));
        self::assertSame(['unknown', 3], $this->checkpointState());
        self::assertSame('pending', $this->outboxStatus());
        self::assertSame(0, $this->inboxCount());
        self::assertFalse($this->effectCount());
    }

    #[Test]
    #[Group('fail-closed')]
    public function acknowledgementWithoutReceiptCannotBeTreatedAsReplay(): void
    {
        $running = $this->running();
        $this->database->executeStatement('UPDATE kc_ai_outbox_proof SET status = ?', ['acknowledged']);
        self::assertSame(ProofOutcome::Unconfirmed, $this->outbox->deliver($running, $this->fixture->at));
        self::assertFalse($this->effectCount());
    }

    #[Test]
    #[Group('fail-closed')]
    public function expiredWorkerCannotDeliverOrReadAnExistingReceipt(): void
    {
        $running = $this->running();
        $expiry = $running->binding->expiresAt;
        self::assertSame(ProofOutcome::Denied, $this->outbox->deliver($running, $expiry));
        self::assertSame('pending', $this->outboxStatus());
        self::assertSame(0, $this->inboxCount());
        self::assertFalse($this->effectCount());
        self::assertSame(ProofOutcome::Delivered, $this->outbox->deliver($running, $this->fixture->at));
        self::assertSame(ProofOutcome::Denied, $this->outbox->deliver($running, $expiry));
        self::assertSame(1, $this->effectCount());
    }

    #[Test]
    #[Group('fail-closed')]
    public function duplicateEffectEvidenceCannotConfirmReplay(): void
    {
        $running = $this->running();
        self::assertSame(ProofOutcome::Delivered, $this->outbox->deliver($running, $this->fixture->at));
        $this->database->executeStatement('UPDATE kc_ai_effect_proof SET effect_count = 2');
        self::assertSame(ProofOutcome::Unconfirmed, $this->outbox->deliver($running, $this->fixture->at));
        self::assertSame(2, $this->effectCount());
        self::assertSame(['running', 2], $this->checkpointState());
    }

    private function authorized(): InvocationCheckpoint
    {
        $record = $this->fixture->record();
        self::assertSame(ProofOutcome::Inserted, $this->checkpoints->register($record, $this->fixture->at));
        self::assertSame(ProofOutcome::Saved, $this->checkpoints->compareAndSwap(
            checkpoint: $record,
            expected: $record->revision,
            observation: InvocationObservation::AuthorizationVerified,
            at: $this->fixture->at,
        ));

        return $this->fixture->transition($record, InvocationObservation::AuthorizationVerified);
    }

    private function enqueue(InvocationCheckpoint $authorized): ProofOutcome
    {
        return $this->checkpoints->compareAndSwap(
            checkpoint: $authorized,
            expected: $authorized->revision,
            observation: InvocationObservation::DispatchIntentCommitted,
            at: $this->fixture->at,
        );
    }

    private function running(): InvocationCheckpoint
    {
        $authorized = $this->authorized();
        self::assertSame(ProofOutcome::Saved, $this->enqueue($authorized));

        return $this->fixture->transition($authorized, InvocationObservation::DispatchIntentCommitted);
    }

    /** @return array<int, mixed>|false */
    private function checkpointState(): array|false
    {
        return $this->database->executeQuery('SELECT state, revision FROM kc_ai_checkpoint_proof')->fetchNumeric();
    }

    private function outboxStatus(): mixed
    {
        return $this->database->executeQuery('SELECT status FROM kc_ai_outbox_proof')->fetchOne();
    }

    private function inboxCount(): mixed
    {
        return $this->database->executeQuery('SELECT COUNT(*) FROM kc_ai_inbox_proof')->fetchOne();
    }

    private function effectCount(): mixed
    {
        return $this->database->executeQuery('SELECT effect_count FROM kc_ai_effect_proof')->fetchOne();
    }
}
