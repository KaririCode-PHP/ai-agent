<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use DateTimeZone;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;

/** Explicit SQL projection, not a production mapper or hydrator. */
final class StoredCheckpointProof
{
    /** @return list<string> */
    public static function identity(InvocationCheckpoint $checkpoint): array
    {
        $binding = $checkpoint->binding;
        $identity = $checkpoint->identity;

        return [
            $binding->tenantId, $identity->invocationId, $identity->correlationId,
            $identity->idempotencyKey, $identity->attemptId, $binding->actorId,
            $binding->target->action, $binding->target->resource, $binding->target->tool,
            $binding->target->argumentsDigest, $binding->requestHash,
            $binding->expiresAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }

    /** @return list<string> */
    public static function request(InvocationCheckpoint $checkpoint): array
    {
        $binding = $checkpoint->binding;

        return [
            $binding->actorId, $binding->target->action, $binding->target->resource,
            $binding->target->tool, $binding->target->argumentsDigest, $binding->requestHash,
        ];
    }
}
