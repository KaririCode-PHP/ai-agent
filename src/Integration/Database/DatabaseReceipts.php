<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Integration\Database;

use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
use KaririCode\AI\Agent\Invocation\DispatchClaim;
use KaririCode\AI\Agent\Invocation\InvocationText;
use KaririCode\AI\Agent\Persistence\InboxStore;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\Database\Contract\Connection;

/** Append-only receipts on a dedicated autocommit writer. @internal */
final readonly class DatabaseReceipts implements InboxStore, DispatchClaim
{
    public function __construct(private Connection $writer) {}

    #[\Override]
    public function claim(AuthorizationBinding $binding, string $attemptKey): bool
    {
        $result = $this->append(channel: 'dispatch', tenant: $binding->tenantId, key: $attemptKey, digest: $binding->requestHash);
        if ($result === PersistenceOutcome::Unconfirmed) {
            throw \KaririCode\Database\Exception\QueryException::executeFailed();
        }

        return $result === PersistenceOutcome::Inserted;
    }

    #[\Override]
    public function record(string $tenantId, string $messageId, string $requestHash): PersistenceOutcome
    {
        return $this->append(channel: 'inbox', tenant: $tenantId, key: $messageId, digest: $requestHash);
    }

    private function append(string $channel, string $tenant, string $key, string $digest): PersistenceOutcome
    {
        if (!InvocationText::isBounded($tenant, 128) || !InvocationText::isBounded($key, 255) || !InvocationText::isDigest($digest)) {
            return PersistenceOutcome::Denied;
        }

        $keys = [hash('sha256', $tenant), $channel, hash('sha256', $key)];
        try {
            if ($this->writer->isTransactionActive()) {
                return PersistenceOutcome::Denied;
            }

            $count = $this->writer->executeStatement(
                'INSERT INTO kc_ai_agent_receipt (tenant_key, channel, message_key, request_hash) VALUES (?, ?, ?, ?)',
                [...$keys, $digest],
            );

            return $count === 1 ? PersistenceOutcome::Inserted : PersistenceOutcome::Unconfirmed;
        } catch (\Throwable) {
            return $this->compare($keys, $digest);
        }
    }

    /** @param list<string> $keys */
    private function compare(array $keys, string $digest): PersistenceOutcome
    {
        try {
            $row = $this->writer->executeQuery(
                'SELECT request_hash FROM kc_ai_agent_receipt WHERE tenant_key = ? AND channel = ? AND message_key = ?',
                $keys,
            )->fetchNumeric();
            if ($row === false) {
                return PersistenceOutcome::Unconfirmed;
            }

            return $row === [$digest] ? PersistenceOutcome::Replayed : PersistenceOutcome::Conflict;
        } catch (\Throwable) {
            return PersistenceOutcome::Unconfirmed;
        }
    }
}
