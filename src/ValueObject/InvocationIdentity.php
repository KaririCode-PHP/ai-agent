<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use KaririCode\AI\Agent\Core\InvocationText;

/**
 * The four names of one invocation. The application chooses them, and each one belongs to its tenant.
 *
 * - The invocation id names the record.
 * - The correlation id is the same for everything that one question caused.
 * - The idempotency key is the same when the same request comes again. A new try after an end has a new one.
 * - The attempt id names the call to the provider, so that the provider can be asked about it.
 *
 * Preconditions: the key has 16 to 255 of the characters A-Z a-z 0-9 . _ ~ -
 * and each id 1 to 128 characters in UTF-8, none of them a control character.
 * Another text gives null. The ids are stored, so they hold no personal data.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
 *
 * $identity = InvocationIdentity::from(
 *     invocationId: bin2hex(random_bytes(16)),
 *     correlationId: 'question-7',
 *     idempotencyKey: 'invoice-42-42-42-42',
 *     attemptId: bin2hex(random_bytes(16)),
 * );
 * assert($identity?->idempotencyKey === 'invoice-42-42-42-42');
 *
 * // a key that is too short
 * assert(InvocationIdentity::from(
 *     invocationId: 'inv-1',
 *     correlationId: 'question-7',
 *     idempotencyKey: 'invoice-42',
 *     attemptId: 'attempt-1',
 * ) === null);
 * ```
 *
 * References: KC-AI-011-R07; ADR-002.
 *
 * @experimental
 */
final readonly class InvocationIdentity
{
    private function __construct(
        public string $invocationId,
        public string $correlationId,
        public string $idempotencyKey,
        public string $attemptId,
    ) {}

    public static function from(string $invocationId, string $correlationId, string $idempotencyKey, string $attemptId): ?self
    {
        return InvocationText::isBounded($invocationId, 128)
            && InvocationText::isBounded($correlationId, 128)
            && InvocationText::isKey($idempotencyKey)
            && InvocationText::isBounded($attemptId, 128)
                ? new self(invocationId: $invocationId, correlationId: $correlationId, idempotencyKey: $idempotencyKey, attemptId: $attemptId)
                : null;
    }
}
