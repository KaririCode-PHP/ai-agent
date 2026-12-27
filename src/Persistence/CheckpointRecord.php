<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;

/**
 * Durable checkpoint envelope carrying a monotonic worker fencing token (AI-005).
 * A worker holding a stale fenceToken cannot overwrite a newer checkpoint state.
 *
 * @api
 */
final readonly class CheckpointRecord
{
    public function __construct(
        public InvocationCheckpoint $checkpoint,
        public int $fenceToken,
    ) {}
}
