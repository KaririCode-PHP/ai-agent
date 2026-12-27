<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Invocation\InvocationRevision;

/**
 * Durable tenant-scoped checkpoint and atomic outbox port (AI-005).
 *
 * Implementations MUST persist the checkpoint transition and any accompanying
 * OutboxRecord inside a single database transaction and enforce fencing so a
 * stale worker cannot overwrite a newer revision or fenceToken.
 *
 * @api
 */
interface CheckpointStore
{
    /** @phpstan-impure */
    public function register(InvocationCheckpoint $checkpoint, int $fenceToken): PersistenceOutcome;

    /** @phpstan-impure */
    public function commitTransition(
        CheckpointRecord $next,
        InvocationRevision $expectedRevision,
        ?OutboxRecord $outbox = null,
    ): PersistenceOutcome;

    public function load(string $tenantId, string $invocationId): ?CheckpointRecord;
}
