<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

/**
 * Tenant-scoped inbound message deduplication port (AI-005).
 *
 * @api
 */
interface InboxStore
{
    /** @phpstan-impure */
    public function record(string $tenantId, string $messageId, string $requestHash): PersistenceOutcome;
}
