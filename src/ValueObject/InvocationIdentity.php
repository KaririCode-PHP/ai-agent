<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use KaririCode\AI\Agent\Core\InvocationText;

/** Stable invocation, correlation, tenant-scoped key and attempt identifiers. @internal */
final readonly class InvocationIdentity
{
    private function __construct(
        public string $invocationId,
        public string $correlationId,
        public string $idempotencyKey,
        public string $attemptId,
    ) {}

    public static function from(
        string $invocationId,
        string $correlationId,
        string $idempotencyKey,
        string $attemptId,
    ): ?self {
        if (!InvocationText::isBounded($invocationId, 128)
            || !InvocationText::isBounded($correlationId, 128)
            || !InvocationText::isKey($idempotencyKey)
            || !InvocationText::isBounded($attemptId, 128)
        ) {
            return null;
        }

        return new self(
            invocationId: $invocationId,
            correlationId: $correlationId,
            idempotencyKey: $idempotencyKey,
            attemptId: $attemptId,
        );
    }
}
