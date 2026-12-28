<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Integration\Database;

use Closure;
use KaririCode\AI\Agent\Invocation\InvocationText;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\CheckpointRecord;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Exception\QueryException;

/** Host-assigned worker identity and trusted shared clock in integer seconds. @internal */
final readonly class DatabaseLease
{
    /** @param Closure(): int $clock */
    private function __construct(public string $owner, private int $seconds, private Closure $clock) {}

    /** @param Closure(): int $clock */
    public static function forWorker(string $worker, int $seconds, Closure $clock): ?self
    {
        if (!InvocationText::isBounded($worker, 128) || $seconds < 1) {
            return null;
        }

        return new self(owner: hash('sha256', $worker), seconds: $seconds, clock: $clock);
    }

    private function now(): int
    {
        $now = ($this->clock)();
        if ($now < 0 || $now > PHP_INT_MAX - $this->seconds) {
            throw QueryException::executeFailed();
        }

        return $now;
    }

    public function deadline(): int
    {
        return $this->now() + $this->seconds;
    }

    /** @return array{string, string} */
    private static function lock(Connection $writer, CheckpointRecord $record): array
    {
        $checkpoint = $record->checkpoint;
        $keys = [hash('sha256', $checkpoint->binding->tenantId), hash('sha256', $checkpoint->identity->invocationId)];
        // Sample time only after waiting for competing writes. A no-op may report zero changed rows.
        $writer->executeStatement('UPDATE kc_ai_agent_checkpoint SET fence = fence WHERE tenant_key = ? AND invocation_key = ?', $keys);

        return $keys;
    }

    /** Called inside the same transaction as the guarded mutation. */
    public static function permits(Connection $writer, CheckpointRecord $record, ?self $lease): bool
    {
        $keys = self::lock($writer, $record);
        if ($lease === null) {
            return [null, null] === $writer->executeQuery(
                'SELECT lease_owner, lease_until FROM kc_ai_agent_checkpoint WHERE tenant_key = ? AND invocation_key = ?',
                $keys,
            )->fetchNumeric();
        }

        return $lease->active($writer, $record);
    }

    /** Recheck after a possibly slow receipt commit before granting dispatch. */
    public function active(Connection $writer, CheckpointRecord $record): bool
    {
        $checkpoint = $record->checkpoint;
        $keys = [hash('sha256', $checkpoint->binding->tenantId), hash('sha256', $checkpoint->identity->invocationId)];

        return false !== $writer->executeQuery(
            'SELECT fence FROM kc_ai_agent_checkpoint WHERE tenant_key = ? AND invocation_key = ? AND lease_owner = ? AND lease_until > ? AND fence = ?',
            [...$keys, $this->owner, $this->now(), $record->fenceToken],
        )->fetchNumeric();
    }

    public function renew(Connection $writer, CheckpointRecord $current): PersistenceOutcome
    {
        return $this->change(writer: $writer, current: $current, takeover: false);
    }

    public function takeOver(Connection $writer, CheckpointRecord $current): PersistenceOutcome
    {
        return $this->change(writer: $writer, current: $current, takeover: true);
    }

    private function change(Connection $writer, CheckpointRecord $current, bool $takeover): PersistenceOutcome
    {
        if ($writer->isTransactionActive() || $current->checkpoint->state->isTerminal() || ($takeover && $current->fenceToken === PHP_INT_MAX)) {
            return PersistenceOutcome::Denied;
        }

        try {
            return true === $writer->transactional(function (Connection $db) use ($current, $takeover): bool {
                $keys = self::lock($db, $current);
                if (!$this->update(writer: $db, current: $current, keys: $keys, takeover: $takeover)) {
                    return false;
                }

                if ($takeover && $current->checkpoint->state === InvocationState::Running) {
                    self::transferIntent(writer: $db, current: $current, keys: $keys);
                }

                return true;
            }) ? PersistenceOutcome::Saved : PersistenceOutcome::Conflict;
        } catch (\Throwable) {
            return PersistenceOutcome::Unconfirmed;
        }
    }

    /** @param array{string, string} $keys */
    private function update(Connection $writer, CheckpointRecord $current, array $keys, bool $takeover): bool
    {
        $now = $this->now();
        $until = $now + $this->seconds;
        $checkpoint = $current->checkpoint;
        $fence = $current->fenceToken;
        $params = [$this->owner, $until, $takeover ? $fence + 1 : $fence, ...$keys, DatabaseCheckpoints::digest($checkpoint), $checkpoint->state->value, $checkpoint->revision->value, $fence];
        $sql = 'UPDATE kc_ai_agent_checkpoint SET lease_owner = ?, lease_until = ?, fence = ? WHERE tenant_key = ? AND invocation_key = ? AND binding_hash = ? AND phase = ? AND revision = ? AND fence = ? AND ';
        $count = $takeover
            ? $writer->executeStatement($sql . 'lease_owner IS NOT NULL AND lease_until <= ?', [...$params, $now])
            : $writer->executeStatement($sql . 'lease_owner = ? AND lease_until > ? AND lease_until < ?', [...$params, $this->owner, $now, $until]);
        if ($count > 1) {
            throw QueryException::executeFailed();
        }

        return $count === 1;
    }

    /** @param array{string, string} $keys */
    private static function transferIntent(Connection $writer, CheckpointRecord $current, array $keys): void
    {
        $checkpoint = $current->checkpoint;
        $count = $writer->executeStatement(
            "UPDATE kc_ai_agent_outbox SET fence = ? WHERE tenant_key = ? AND invocation_key = ? AND request_hash = ? AND attempt_id = ? AND dispatch_revision = ? AND fence = ? AND status IN ('pending', 'claimed')",
            [$current->fenceToken + 1, ...$keys, $checkpoint->binding->requestHash, $checkpoint->identity->attemptId, $checkpoint->revision->value, $current->fenceToken],
        );
        if ($count !== 1) {
            throw QueryException::executeFailed();
        }
    }
}
