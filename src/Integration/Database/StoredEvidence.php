<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Integration\Database;

use DateTimeImmutable;
use KaririCode\AI\Agent\ValueObject\InvocationCheckpoint;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;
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

    /**
     * Keeps what the reference says, with the time when it said so for the first time. Answers false, and keeps nothing,
     * when another invocation of the tenant has the reference: as evidence, or as the id that its effect returned.
     */
    public function keep(InvocationCheckpoint $invocation, ReconciliationRecord $evidence, DateTimeImmutable $at): bool
    {
        [$tenant, $reference, $mine] = self::keys($invocation, $evidence);
        $seen = $evidence->happened ? 'success_seen_at' : 'absence_seen_at';
        // One look decides. A second one could see what another worker wrote after the first.
        $owner = $this->owner($tenant, $reference);
        if ($owner === $mine) {
            $this->writer->executeStatement(
                sql: "UPDATE kc_ai_agent_evidence SET {$seen} = COALESCE({$seen}, ?) WHERE tenant_key = ? AND reference_key = ? AND invocation_key = ?",
                params: [StoredCheckpoint::micros($at), $tenant, $reference, $mine],
                types: [ParameterType::INTEGER->value],
            );

            return true;
        }

        if ($owner !== null || $this->wasReturnedByAnother(tenant: $tenant, reference: $reference, mine: $mine)) {
            return false;
        }

        $this->writer->insert(
            table: 'kc_ai_agent_evidence',
            data: [$seen => StoredCheckpoint::micros($at), 'tenant_key' => $tenant, 'reference_key' => $reference, 'invocation_key' => $mine, 'reference' => $evidence->reference],
            types: [ParameterType::INTEGER->value],
        );

        return true;
    }

    /** Whether the reference is evidence for another invocation of the tenant. */
    public function belongsToAnother(InvocationCheckpoint $invocation, ReconciliationRecord $evidence): bool
    {
        [$tenant, $reference, $mine] = self::keys($invocation, $evidence);

        return !\in_array($this->owner($tenant, $reference), [null, $mine], true);
    }

    /** @return array{string, string, string} the keys of the tenant, of the reference and of the invocation */
    private static function keys(InvocationCheckpoint $invocation, ReconciliationRecord $evidence): array
    {
        $keys = StoredCheckpoint::keys($invocation);

        return [$keys['tenant_key'], hash('sha256', $evidence->reference), $keys['invocation_key']];
    }

    /** The key of the invocation that the reference is evidence for, or null when it is evidence for none. */
    private function owner(string $tenant, string $reference): ?string
    {
        $owner = $this->writer->executeQuery('SELECT invocation_key FROM kc_ai_agent_evidence WHERE tenant_key = ? AND reference_key = ?', [$tenant, $reference])->fetchOne();

        if (!\is_string($owner)) {
            return null;
        }

        return $owner;
    }

    private function wasReturnedByAnother(string $tenant, string $reference, string $mine): bool
    {
        return $this->writer->executeQuery(
            'SELECT 1 FROM kc_ai_agent_checkpoint WHERE tenant_key = ? AND reference_key = ? AND invocation_key <> ?',
            [$tenant, $reference, $mine],
        )->fetchNumeric() !== false;
    }
}
