<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Integration\Database;

use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
use KaririCode\AI\Agent\Invocation\DispatchClaim;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\CheckpointRecord;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Exception\QueryException;

/** Single-use claim for PreDispatchGate. A committed claim is never requeued on timeout. @internal */
final readonly class DatabaseOutboxClaim implements DispatchClaim
{
    public function __construct(private Connection $writer, private CheckpointRecord $running, private ?DatabaseLease $lease = null) {}

    #[\Override]
    public function claim(AuthorizationBinding $binding, string $attemptKey): bool
    {
        $checkpoint = $this->running->checkpoint;
        if ($this->writer->isTransactionActive() || $checkpoint->state !== InvocationState::Running
            || $binding !== $checkpoint->binding || $attemptKey !== $checkpoint->identity->attemptId) {
            return false;
        }

        $claimed = true === $this->writer->transactional(function (Connection $writer) use ($binding, $attemptKey): bool {
            if (!DatabaseLease::permits(writer: $writer, record: $this->running, lease: $this->lease) || !$this->acquire($writer)) {
                return false;
            }

            $count = $writer->executeStatement(
                'INSERT INTO kc_ai_agent_receipt (tenant_key, channel, message_key, request_hash) VALUES (?, ?, ?, ?)',
                [hash('sha256', $binding->tenantId), 'dispatch', hash('sha256', $attemptKey), $binding->requestHash],
            );
            if ($count !== 1) {
                throw QueryException::executeFailed();
            }

            return true;
        });

        return $claimed && ($this->lease === null || $this->lease->active($this->writer, $this->running));
    }

    private function acquire(Connection $writer): bool
    {
        $checkpoint = $this->running->checkpoint;
        $binding = $checkpoint->binding;
        $identity = $checkpoint->identity;
        $count = $writer->executeStatement(
            sql: "UPDATE kc_ai_agent_outbox SET status = 'claimed'
                WHERE tenant_key = ? AND invocation_key = ? AND attempt_id = ? AND request_hash = ?
                AND dispatch_revision = ? AND fence = ? AND status = 'pending'
                AND EXISTS (SELECT 1 FROM kc_ai_agent_checkpoint c
                    WHERE c.tenant_key = kc_ai_agent_outbox.tenant_key AND c.invocation_key = kc_ai_agent_outbox.invocation_key
                    AND c.binding_hash = ? AND c.phase = 'running' AND c.revision = kc_ai_agent_outbox.dispatch_revision
                    AND c.fence = kc_ai_agent_outbox.fence)",
            params: [hash('sha256', $binding->tenantId), hash('sha256', $identity->invocationId), $identity->attemptId, $binding->requestHash, $checkpoint->revision->value, $this->running->fenceToken, DatabaseCheckpoints::digest($checkpoint)],
            types: [4 => ParameterType::INTEGER->value, 5 => ParameterType::INTEGER->value],
        );

        return match ($count) {
            0 => false,
            1 => true,
            default => throw QueryException::executeFailed(),
        };
    }
}
