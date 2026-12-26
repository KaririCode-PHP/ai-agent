<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;

/**
 * Development-only cooperative target: the inbox marker, synthetic counter
 * and acknowledgement are all on one database connection and transaction.
 * There is no external tool, broker, authorization service or dispatch permit.
 */
final readonly class DatabaseOutboxProofStore
{
    private const string ACCEPT = 'INSERT INTO kc_ai_inbox_proof (tenant_id, invocation_id, attempt_id, idempotency_key, request_hash, dispatch_revision) SELECT o.tenant_id, o.invocation_id, o.attempt_id, o.idempotency_key, o.request_hash, o.dispatch_revision FROM kc_ai_outbox_proof o JOIN kc_ai_checkpoint_proof c ON c.tenant_id = o.tenant_id AND c.invocation_id = o.invocation_id AND c.attempt_id = o.attempt_id AND c.idempotency_key = o.idempotency_key AND c.request_hash = o.request_hash WHERE o.tenant_id = ? AND o.invocation_id = ? AND o.attempt_id = ? AND o.idempotency_key = ? AND o.request_hash = ? AND o.dispatch_revision = ? AND o.status = ? AND c.state = ? AND c.revision = o.dispatch_revision AND c.correlation_id = ? AND c.actor_id = ? AND c.action = ? AND c.resource = ? AND c.tool = ? AND c.arguments_digest = ? AND c.expires_at = ? ON CONFLICT DO NOTHING';
    private const string EFFECT = 'INSERT INTO kc_ai_effect_proof (tenant_id, attempt_id, effect_count) VALUES (?, ?, 1) ON CONFLICT (tenant_id, attempt_id) DO UPDATE SET effect_count = kc_ai_effect_proof.effect_count + 1';
    private const string ACK = 'UPDATE kc_ai_outbox_proof SET status = ? WHERE tenant_id = ? AND invocation_id = ? AND attempt_id = ? AND idempotency_key = ? AND request_hash = ? AND dispatch_revision = ? AND status = ?';
    private const string READ = 'SELECT o.status, i.request_hash, e.effect_count FROM kc_ai_outbox_proof o LEFT JOIN kc_ai_inbox_proof i ON i.tenant_id = o.tenant_id AND i.attempt_id = o.attempt_id AND i.invocation_id = o.invocation_id AND i.idempotency_key = o.idempotency_key AND i.request_hash = o.request_hash AND i.dispatch_revision = o.dispatch_revision LEFT JOIN kc_ai_effect_proof e ON e.tenant_id = i.tenant_id AND e.attempt_id = i.attempt_id WHERE o.tenant_id = ? AND o.invocation_id = ? AND o.attempt_id = ? AND o.idempotency_key = ? AND o.request_hash = ? AND o.dispatch_revision = ?';

    public function __construct(
        private Connection $connection,
        private ContextStorage $context,
    ) {}

    /** @param (Closure(): void)|null $afterCounter Synthetic fault-injection only. */
    public function deliver(
        InvocationCheckpoint $running,
        DateTimeImmutable $at,
        ?Closure $afterCounter = null,
    ): ProofOutcome {
        try {
            if ($running->state !== InvocationState::Running
                || !$running->binding->matchesContext(context: $this->context, target: $running->binding->target, at: $at)
                || $this->connection->isTransactionActive()
            ) {
                return ProofOutcome::Denied;
            }

            $result = $this->connection->transactional(
                fn(Connection $writer): ProofOutcome => $this->localTransaction(writer: $writer, record: $running, afterCounter: $afterCounter),
            );

            return $result instanceof ProofOutcome ? $result : ProofOutcome::Unconfirmed;
        } catch (\Throwable) {
            return ProofOutcome::Unconfirmed;
        }
    }

    /** @param (Closure(): void)|null $afterCounter */
    private function localTransaction(Connection $writer, InvocationCheckpoint $record, ?Closure $afterCounter): ProofOutcome
    {
        $count = $writer->executeStatement(
            sql: self::ACCEPT,
            params: [...OutboxRowProof::identity($record), 'pending', InvocationState::Running->value, ...OutboxRowProof::checkpointBinding($record)],
            types: [5 => ParameterType::INTEGER->value],
        );
        if ($count === 0) {
            return $this->checkReplay($writer, $record);
        }
        self::one($count);

        self::one($writer->executeStatement(self::EFFECT, [$record->binding->tenantId, $record->identity->attemptId]));
        if ($afterCounter !== null) {
            $afterCounter();
        }
        self::one($writer->executeStatement(
            sql: self::ACK,
            params: ['acknowledged', ...OutboxRowProof::identity($record), 'pending'],
            types: [6 => ParameterType::INTEGER->value],
        ));

        return ProofOutcome::Delivered;
    }

    private function checkReplay(Connection $writer, InvocationCheckpoint $record): ProofOutcome
    {
        $stored = $writer->executeQuery(
            sql: self::READ,
            params: OutboxRowProof::identity($record),
            types: [5 => ParameterType::INTEGER->value],
        )->fetchNumeric();

        if ($stored === false) {
            return ProofOutcome::Denied;
        }

        return $stored === ['acknowledged', $record->binding->requestHash, 1]
            ? ProofOutcome::Replayed
            : ProofOutcome::Unconfirmed;
    }

    private static function one(int $count): void
    {
        if ($count !== 1) {
            throw new \LogicException('Unexpected row count in cooperative effect proof.');
        }
    }
}
