<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;

/** Independent processes delivering synthetic cooperative database effects. */
final readonly class PersistentOutboxProof
{
    public function __construct(private ProofConnection $database) {}

    public function run(): void
    {
        foreach ([4, 16] as $workers) {
            $this->raceDelivery($workers);
        }

        $this->killBeforeEnqueueCommit();
        $this->killAfterEnqueue();
        $this->killBeforeAcknowledgement();
        $this->killAfterDelivery();
    }

    private function raceDelivery(int $workers): void
    {
        $fixture = new CheckpointFixture(tenant: 'tenant-delivery-' . $workers);
        $running = $this->running($fixture);
        $results = (new CheckpointProcessRace())->run($workers, fn(int $index): ProofOutcome => $this->deliver($fixture, $running));
        $counts = array_count_values($results);
        self::require(\count($counts) === 2
            && ($counts[ProofOutcome::Delivered->name] ?? 0) === 1
            && ($counts[ProofOutcome::Replayed->name] ?? 0) === $workers - 1);
        $this->verifyDelivery($running);
        echo 'PASS tenant-delivery-' . $workers . ' one cooperative counter and exact replays' . PHP_EOL;
    }

    private function killBeforeEnqueueCommit(): void
    {
        $fixture = new CheckpointFixture(tenant: 'tenant-intent-before-commit');
        $authorized = $this->authorized($fixture);
        CheckpointProcessCrash::run(function () use ($fixture, $authorized): void {
            (new DatabaseCheckpointProofStore(
                connection: $this->database->open(),
                context: $fixture->context,
                afterIntent: static function (): void {
                    CheckpointProcessCrash::terminate();
                },
            ))->compareAndSwap(
                checkpoint: $authorized,
                expected: $authorized->revision,
                observation: InvocationObservation::DispatchIntentCommitted,
                at: $fixture->at,
            );
            throw new \LogicException('Synthetic before-commit hook was not reached.');
        });

        $reader = $this->database->open();
        $tenant = $authorized->binding->tenantId;
        self::require($reader->executeQuery('SELECT state, revision FROM kc_ai_checkpoint_proof WHERE tenant_id = ?', [$tenant])->fetchNumeric() === ['authorized', 1]);
        self::require($reader->executeQuery('SELECT COUNT(*) FROM kc_ai_outbox_proof WHERE tenant_id = ?', [$tenant])->fetchOne() === 0);
        self::require($this->enqueue($fixture, $authorized) === ProofOutcome::Saved);
        $running = $fixture->transition($authorized, InvocationObservation::DispatchIntentCommitted);
        $this->verifyPending($running);
        self::require($this->deliver($fixture, $running) === ProofOutcome::Delivered);
        $this->verifyDelivery($running);
        echo 'PASS process killed before checkpoint and outbox commit; neither write persists, fresh local delivery succeeds once' . PHP_EOL;
    }

    private function killAfterEnqueue(): void
    {
        $fixture = new CheckpointFixture(tenant: 'tenant-enqueue-death');
        $authorized = $this->authorized($fixture);
        CheckpointProcessCrash::run(function () use ($fixture, $authorized): void {
            self::require($this->enqueue($fixture, $authorized) === ProofOutcome::Saved);
        });

        $running = $fixture->transition($authorized, InvocationObservation::DispatchIntentCommitted);
        $this->verifyPending($running);
        self::require($this->deliver($fixture, $running) === ProofOutcome::Delivered);
        $this->verifyDelivery($running);
        echo 'PASS process killed after checkpoint and outbox commit; restart delivers pending local intent once' . PHP_EOL;
    }

    private function killBeforeAcknowledgement(): void
    {
        $fixture = new CheckpointFixture(tenant: 'tenant-delivery-before-ack');
        $running = $this->running($fixture);
        CheckpointProcessCrash::run(function () use ($fixture, $running): void {
            (new DatabaseOutboxProofStore($this->database->open(), $fixture->context))->deliver(
                running: $running,
                at: $fixture->at,
                afterCounter: static function (): void {
                    CheckpointProcessCrash::terminate();
                },
            );
            // Reaching here means the intended effect/ack boundary was not hit.
            throw new \LogicException('Synthetic crash hook was not reached.');
        });

        $this->verifyPending($running);
        self::require($this->deliver($fixture, $running) === ProofOutcome::Delivered);
        $this->verifyDelivery($running);
        echo 'PASS process killed between local counter and acknowledgement; rollback then single cooperative delivery' . PHP_EOL;
    }

    private function killAfterDelivery(): void
    {
        $fixture = new CheckpointFixture(tenant: 'tenant-delivery-after-ack');
        $running = $this->running($fixture);
        CheckpointProcessCrash::run(function () use ($fixture, $running): void {
            self::require($this->deliver($fixture, $running) === ProofOutcome::Delivered);
        });

        self::require($this->deliver($fixture, $running) === ProofOutcome::Replayed);
        $this->verifyDelivery($running);
        echo 'PASS process killed after local inbox/counter/ack commit; replay cannot repeat the cooperative effect' . PHP_EOL;
    }

    private function authorized(CheckpointFixture $fixture): InvocationCheckpoint
    {
        $record = $fixture->record();
        $store = new DatabaseCheckpointProofStore($this->database->open(), $fixture->context);
        self::require($store->register($record, $fixture->at) === ProofOutcome::Inserted);
        self::require($store->compareAndSwap(
            checkpoint: $record,
            expected: $record->revision,
            observation: InvocationObservation::AuthorizationVerified,
            at: $fixture->at,
        ) === ProofOutcome::Saved);

        return $fixture->transition($record, InvocationObservation::AuthorizationVerified);
    }

    private function running(CheckpointFixture $fixture): InvocationCheckpoint
    {
        $authorized = $this->authorized($fixture);
        self::require($this->enqueue($fixture, $authorized) === ProofOutcome::Saved);

        return $fixture->transition($authorized, InvocationObservation::DispatchIntentCommitted);
    }

    private function enqueue(CheckpointFixture $fixture, InvocationCheckpoint $authorized): ProofOutcome
    {
        return (new DatabaseCheckpointProofStore($this->database->open(), $fixture->context))->compareAndSwap(
            checkpoint: $authorized,
            expected: $authorized->revision,
            observation: InvocationObservation::DispatchIntentCommitted,
            at: $fixture->at,
        );
    }

    private function deliver(CheckpointFixture $fixture, InvocationCheckpoint $running): ProofOutcome
    {
        return (new DatabaseOutboxProofStore($this->database->open(), $fixture->context))->deliver($running, $fixture->at);
    }

    private function verifyPending(InvocationCheckpoint $running): void
    {
        $database = $this->database->open();
        $tenant = $running->binding->tenantId;
        self::require($database->executeQuery('SELECT state, revision FROM kc_ai_checkpoint_proof WHERE tenant_id = ?', [$tenant])->fetchNumeric() === ['running', 2]);
        self::require($database->executeQuery('SELECT status FROM kc_ai_outbox_proof WHERE tenant_id = ?', [$tenant])->fetchOne() === 'pending');
        self::require($database->executeQuery('SELECT COUNT(*) FROM kc_ai_inbox_proof WHERE tenant_id = ?', [$tenant])->fetchOne() === 0);
        self::require($database->executeQuery('SELECT COUNT(*) FROM kc_ai_effect_proof WHERE tenant_id = ?', [$tenant])->fetchOne() === 0);
    }

    private function verifyDelivery(InvocationCheckpoint $running): void
    {
        $database = $this->database->open();
        $tenant = $running->binding->tenantId;
        self::require($database->executeQuery('SELECT state, revision FROM kc_ai_checkpoint_proof WHERE tenant_id = ?', [$tenant])->fetchNumeric() === ['running', 2]);
        self::require($database->executeQuery('SELECT status FROM kc_ai_outbox_proof WHERE tenant_id = ?', [$tenant])->fetchOne() === 'acknowledged');
        self::require($database->executeQuery('SELECT COUNT(*) FROM kc_ai_inbox_proof WHERE tenant_id = ?', [$tenant])->fetchOne() === 1);
        self::require($database->executeQuery('SELECT effect_count FROM kc_ai_effect_proof WHERE tenant_id = ?', [$tenant])->fetchOne() === 1);
    }

    private static function require(bool $condition): void
    {
        if (!$condition) {
            throw new \LogicException('Cooperative outbox proof failed.');
        }
    }
}
