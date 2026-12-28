<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

/**
 * Durable transactional outbox intent bound to a checkpoint dispatch revision (AI-005).
 *
 * Preconditions: the fields repeat those of the Running checkpoint it is
 * committed with.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none; a store writes it with the checkpoint.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Persistence\OutboxRecord;
 *
 * $intent = new OutboxRecord(
 *     tenantId: 'acme',
 *     invocationId: 'inv-42',
 *     attemptId: 'attempt-1',
 *     requestHash: hash('sha256', 'refund order 42'),
 *     dispatchRevision: 2,
 *     status: 'pending',
 * );
 *
 * assert($intent->status === 'pending' && $intent->dispatchRevision === 2);
 * ```
 *
 * References: KC-AI-011-R03; ADR-AI-005.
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
