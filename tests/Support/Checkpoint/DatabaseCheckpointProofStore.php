<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\CheckpointOutcome;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Invocation\InvocationRecheck;
use KaririCode\AI\Agent\Invocation\InvocationRevision;
use KaririCode\AI\Agent\Lifecycle\InvocationLifecycle;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;

/**
 * Executable development proof of tenant-scoped uniqueness and durable CAS.
 * This test-only adapter cannot authorize or dispatch effects and never
 * reconstitutes a domain checkpoint from stored data.
 */
final readonly class DatabaseCheckpointProofStore
{
    private const string INSERT = 'INSERT INTO kc_ai_checkpoint_proof (tenant_id, invocation_id, correlation_id, idempotency_key, attempt_id, actor_id, action, resource, tool, arguments_digest, request_hash, expires_at, state, revision) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING';
    private const string COMPARE = 'SELECT actor_id, action, resource, tool, arguments_digest, request_hash FROM kc_ai_checkpoint_proof WHERE tenant_id = ? AND idempotency_key = ?';
    private const string INTENT = 'INSERT INTO kc_ai_outbox_proof (tenant_id, invocation_id, attempt_id, idempotency_key, request_hash, dispatch_revision, status) VALUES (?, ?, ?, ?, ?, ?, ?)';
    private const string UPDATE = 'UPDATE kc_ai_checkpoint_proof SET state = ?, revision = ? WHERE tenant_id = ? AND invocation_id = ? AND correlation_id = ? AND idempotency_key = ? AND attempt_id = ? AND actor_id = ? AND action = ? AND resource = ? AND tool = ? AND arguments_digest = ? AND request_hash = ? AND expires_at = ? AND state = ? AND revision = ?';

    /** @param (Closure(): void)|null $afterIntent Synthetic fault-injection only. */
    public function __construct(
        private Connection $connection,
        private ContextStorage $context,
        private ?Closure $afterIntent = null,
    ) {}

    public function register(InvocationCheckpoint $checkpoint, DateTimeImmutable $at): ProofOutcome
    {
        try {
            if (!$this->allows($checkpoint, $at)
                || $checkpoint->state !== InvocationState::Proposed
                || $checkpoint->revision->value !== 0
                || $this->connection->isTransactionActive()
            ) {
                return ProofOutcome::Denied;
            }

            return self::confirmed($this->connection->transactional(
                fn(Connection $writer): ProofOutcome => $this->insert($writer, $checkpoint),
            ));
        } catch (\Throwable) {
            return ProofOutcome::Unconfirmed;
        }
    }

    public function compareAndSwap(
        InvocationCheckpoint $checkpoint,
        InvocationRevision $expected,
        InvocationObservation $observation,
        DateTimeImmutable $at,
    ): ProofOutcome {
        try {
            if (!$this->allows($checkpoint, $at) || $this->connection->isTransactionActive()) {
                return ProofOutcome::Denied;
            }

            $proposal = $checkpoint->prepare(
                expectedRevision: $expected,
                observation: $observation,
                lifecycle: new InvocationLifecycle(),
                recheck: new InvocationRecheck(context: $this->context, target: $checkpoint->binding->target, now: static fn(): DateTimeImmutable => $at),
            );
            if ($proposal->outcome === CheckpointOutcome::RevisionConflict) {
                return ProofOutcome::Conflict;
            }
            if ($proposal->outcome !== CheckpointOutcome::Prepared || $proposal->replacement === null) {
                return ProofOutcome::Denied;
            }

            $next = $proposal->replacement;

            return self::confirmed($this->connection->transactional(
                fn(Connection $writer): ProofOutcome => $this->persistTransition(writer: $writer, old: $checkpoint, next: $next, observation: $observation),
            ));
        } catch (\Throwable) {
            return ProofOutcome::Unconfirmed;
        }
    }

    private function allows(InvocationCheckpoint $checkpoint, DateTimeImmutable $at): bool
    {
        return $checkpoint->binding->matchesContext(
            context: $this->context,
            target: $checkpoint->binding->target,
            at: $at,
        );
    }

    private static function confirmed(mixed $result): ProofOutcome
    {
        return $result instanceof ProofOutcome ? $result : ProofOutcome::Unconfirmed;
    }

    private function insert(Connection $writer, InvocationCheckpoint $checkpoint): ProofOutcome
    {
        $count = $writer->executeStatement(
            sql: self::INSERT,
            params: [...StoredCheckpointProof::identity($checkpoint), $checkpoint->state->value, $checkpoint->revision->value],
            types: [13 => ParameterType::INTEGER->value],
        );
        if ($count === 1) {
            return ProofOutcome::Inserted;
        }
        if ($count !== 0) {
            throw new \LogicException('Unexpected affected rows in checkpoint proof insert.');
        }

        $stored = $writer->executeQuery(self::COMPARE, [$checkpoint->binding->tenantId, $checkpoint->identity->idempotencyKey])->fetchNumeric();

        return $stored === StoredCheckpointProof::request($checkpoint) ? ProofOutcome::Replayed : ProofOutcome::Conflict;
    }

    /**
     * In this synthetic proof, the dispatch-intent transition and its outbox
     * row are one transaction. No external effect has been sent.
     */
    private function persistTransition(
        Connection $writer,
        InvocationCheckpoint $old,
        InvocationCheckpoint $next,
        InvocationObservation $observation,
    ): ProofOutcome {
        $result = $this->update($writer, $old, $next);
        if ($result === ProofOutcome::Saved && $observation === InvocationObservation::DispatchIntentCommitted) {
            $count = $writer->executeStatement(
                sql: self::INTENT,
                params: [...OutboxRowProof::identity($next), 'pending'],
                types: [5 => ParameterType::INTEGER->value],
            );
            if ($count !== 1) {
                throw new \LogicException('Checkpoint proof outbox insert failed.');
            }
            if ($this->afterIntent !== null) {
                ($this->afterIntent)();
            }
        }

        return $result;
    }

    private function update(Connection $writer, InvocationCheckpoint $old, InvocationCheckpoint $next): ProofOutcome
    {
        $count = $writer->executeStatement(
            sql: self::UPDATE,
            params: [$next->state->value, $next->revision->value, ...StoredCheckpointProof::identity($old), $old->state->value, $old->revision->value],
            types: [1 => ParameterType::INTEGER->value, 15 => ParameterType::INTEGER->value],
        );

        return match ($count) {
            1 => ProofOutcome::Saved,
            0 => ProofOutcome::Conflict,
            default => throw new \LogicException('Unexpected affected rows in checkpoint proof update.'),
        };
    }
}
