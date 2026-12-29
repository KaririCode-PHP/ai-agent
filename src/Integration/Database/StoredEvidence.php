<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Integration\Database;

use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;

/**
 * The rows of kc_ai_agent_evidence: one for each reference of a tenant, for the one invocation that it belongs to.
 *
 * @internal
 */
final readonly class StoredEvidence
{
    public function __construct(private Connection $writer) {}

    /** Whether another invocation of the tenant already has the reference: as evidence, or as the id that its effect returned. */
    public function belongsToAnother(InvocationCheckpoint $invocation, ReconciliationRecord $evidence): bool
    {
        $keys = StoredCheckpoint::keys($invocation);
        foreach (['kc_ai_agent_evidence', 'kc_ai_agent_checkpoint'] as $table) {
            $other = $this->writer->executeQuery(
                "SELECT 1 FROM {$table} WHERE tenant_key = ? AND reference_key = ? AND invocation_key <> ?",
                [$keys['tenant_key'], hash('sha256', $evidence->reference), $keys['invocation_key']],
            )->fetchNumeric();
            if ($other !== false) {
                return true;
            }
        }

        return false;
    }

    /** Keeps what the reference says, with the time when it said so for the first time. */
    public function keep(InvocationCheckpoint $invocation, ReconciliationRecord $evidence, DateTimeImmutable $at): void
    {
        $keys = StoredCheckpoint::keys($invocation);
        $row = ['tenant_key' => $keys['tenant_key'], 'reference_key' => hash('sha256', $evidence->reference)];
        $seen = $evidence->happened ? 'success_seen_at' : 'absence_seen_at';
        $isKnown = $this->writer->executeQuery('SELECT 1 FROM kc_ai_agent_evidence WHERE tenant_key = ? AND reference_key = ?', array_values($row))->fetchNumeric() !== false;
        if ($isKnown) {
            $this->writer->executeStatement(
                "UPDATE kc_ai_agent_evidence SET {$seen} = COALESCE({$seen}, ?) WHERE tenant_key = ? AND reference_key = ?",
                [StoredCheckpoint::micros($at), ...array_values($row)],
                [ParameterType::INTEGER->value],
            );

            return;
        }

        $this->writer->insert(
            table: 'kc_ai_agent_evidence',
            data: [$seen => StoredCheckpoint::micros($at), ...$row, 'invocation_key' => $keys['invocation_key'], 'reference' => $evidence->reference],
            types: [ParameterType::INTEGER->value],
        );
    }
}
