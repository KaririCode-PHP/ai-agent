<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

/**
 * Tenant-scoped inbound message deduplication port (AI-005).
 *
 * Preconditions: the tenant was authenticated; the hash is of the whole
 * request.
 *
 * Thread-safety: an implementation records one message id once per tenant.
 *
 * Side effects: keeps the message id and its hash.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Persistence\InboxStore;
 * use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
 *
 * $inbox = new class implements InboxStore {
 *     private array $seen = [];
 *     public function record(string $tenantId, string $messageId,
 *         string $requestHash): PersistenceOutcome
 *     {
 *         $known = $this->seen[$tenantId][$messageId] ?? null;
 *         $this->seen[$tenantId][$messageId] ??= $requestHash;
 *         return match ($known) {
 *             null => PersistenceOutcome::Inserted,
 *             $requestHash => PersistenceOutcome::Replayed,
 *             default => PersistenceOutcome::Conflict,
 *         };
 *     }
 * };
 * $hash = hash('sha256', 'refund order 42');
 *
 * assert($inbox->record('acme', 'msg-1', $hash) === PersistenceOutcome::Inserted);
 * assert($inbox->record('acme', 'msg-1', $hash) === PersistenceOutcome::Replayed);
 * ```
 *
 * References: KC-AI-011-R07; ADR-AI-005.
 *
 * @api
 */
interface InboxStore
{
    /** @phpstan-impure */
    public function record(string $tenantId, string $messageId, string $requestHash): PersistenceOutcome;
}
