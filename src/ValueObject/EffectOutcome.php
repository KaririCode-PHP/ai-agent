<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use KaririCode\AI\Agent\Core\InvocationText;
use KaririCode\AI\Agent\Enum\InvocationState;

/**
 * What an effect says about how it ended.
 *
 * - succeeded(): it happened.
 * - failed(): it did not happen and cannot happen any more. The provider said so.
 * - cancelled(): the provider confirmed that it cancelled the call.
 * - unknown(): everything else. A timeout is always unknown and never a
 *   failure, because the provider may have done the work.
 *
 * The result is for the caller of this one call and is never stored. The
 * reference is stored: an id that the provider returned, such as that of a
 * receipt, and nothing of the content.
 *
 * Preconditions: a reference has 1 to 255 characters in UTF-8, none of them a
 * control character. One of another form is left out and nothing is refused,
 * because the effect has already happened.
 *
 * Thread-safety: immutable. Its result is as safe to share as what it holds.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Enum\InvocationState;
 * use KaririCode\AI\Agent\ValueObject\EffectOutcome;
 *
 * // the answer of a payment provider
 * $outcome = static fn (int $status, string $id): EffectOutcome => match (true) {
 *     $status === 200 => EffectOutcome::succeeded('Invoice 42 is paid.', $id),
 *     $status === 402 => EffectOutcome::failed('The bank declined it.', $id),
 *     default => EffectOutcome::unknown(),
 * };
 *
 * assert($outcome(200, 'receipt-981')->state === InvocationState::Succeeded);
 * assert($outcome(402, 'decline-7')->state === InvocationState::Failed);
 * assert($outcome(504, '')->state === InvocationState::Unknown);
 * ```
 *
 * References: KC-AI-011-R05, R07; INVOCATION_LIFECYCLE.md.
 *
 * @experimental
 */
final readonly class EffectOutcome
{
    private function __construct(
        public InvocationState $state,
        public mixed $result = null,
        public ?string $reference = null,
    ) {}

    public static function succeeded(mixed $result, ?string $reference = null): self
    {
        return new self(state: InvocationState::Succeeded, result: $result, reference: self::fit($reference));
    }

    public static function failed(mixed $result = null, ?string $reference = null): self
    {
        return new self(state: InvocationState::Failed, result: $result, reference: self::fit($reference));
    }

    public static function cancelled(mixed $result = null, ?string $reference = null): self
    {
        return new self(state: InvocationState::CancelledRemote, result: $result, reference: self::fit($reference));
    }

    public static function unknown(mixed $result = null): self
    {
        return new self(state: InvocationState::Unknown, result: $result);
    }

    private static function fit(?string $reference): ?string
    {
        return $reference !== null && InvocationText::isBounded($reference, 255) ? $reference : null;
    }
}
