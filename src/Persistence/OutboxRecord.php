<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

/**
 * Durable transactional outbox intent bound to a checkpoint dispatch revision (AI-005).
 *
 * @api
 */
final readonly class OutboxRecord
{
    public function __construct(
        public string $tenantId,
        public string $invocationId,
        public string $attemptId,
        public string $requestHash,
        public int $dispatchRevision,
        public string $status,
    ) {}
}
