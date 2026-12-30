<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use DateTimeZone;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;

/** Exact synthetic outbox/inbox binding, not production serialization. */
final class OutboxRowProof
{
    /** @return list<string|int> */
    public static function identity(InvocationCheckpoint $record): array
    {
        return [
            $record->binding->tenantId, $record->identity->invocationId,
            $record->identity->attemptId, $record->identity->idempotencyKey,
            $record->binding->requestHash, $record->revision->value,
        ];
    }
    /** @return list<string> */
    public static function checkpointBinding(InvocationCheckpoint $record): array
    {
        $binding = $record->binding;

        return [
            $record->identity->correlationId, $binding->actorId,
            $binding->target->action, $binding->target->resource, $binding->target->tool,
            $binding->target->argumentsDigest,
            $binding->expiresAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }
}
