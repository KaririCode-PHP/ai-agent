<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use KaririCode\AI\Agent\Enum\ExecutionReason;
use KaririCode\AI\Agent\Enum\InvocationState;

/**
 * What execute() knows about a request after a call.
 *
 * - $reason says why: this call ran the effect, an earlier one holds the key,
 *   or something prevented the effect.
 * - $state is how the invocation stands. Null means that this call knows
 *   nothing about it: a conflict, nobody who asks, or a store that did not
 *   confirm the request.
 * - $stored says whether the store confirmed that state. After false the row
 *   can show an earlier one, and recovery ends it.
 * - $result is what the effect returned, when this call ran it.
 * - $reference is the id that the effect returned.
 * - $failure is the first exception that the library caught: of the policy, the
 *   context, the clock or the store before the effect, of the effect, or of the
 *   store after it. It is for the log of the application alone. It can hold a
 *   statement of the database or data of the provider, so no person and no
 *   model may see it. The library never stores it.
 *
 * A second caller gets the state and never the result, because the store does
 * not keep it. An application that wants to give the earlier answer again
 * stores it itself, inside the effect and under the idempotency key.
 *
 * Preconditions: none. Applications read it and build it only in their tests.
 *
 * Thread-safety: immutable. Its result is as safe to share as what it holds.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Enum\ExecutionReason;
 * use KaririCode\AI\Agent\Enum\InvocationState;
 * use KaririCode\AI\Agent\ValueObject\ExecutionResult;
 *
 * $tell = static fn (ExecutionResult $result): string => match ($result->state) {
 *     InvocationState::Succeeded => 'Invoice 42 is paid.',
 *     InvocationState::Failed, InvocationState::Denied,
 *     InvocationState::CancelledLocal, InvocationState::CancelledRemote => 'Invoice 42 is not paid.',
 *     default => 'We do not know yet whether invoice 42 is paid. Do not pay it again.',
 * };
 *
 * $first = new ExecutionResult(ExecutionReason::EffectRan, InvocationState::Unknown, stored: true);
 * assert($tell($first) === 'We do not know yet whether invoice 42 is paid. Do not pay it again.');
 *
 * // recovery found the receipt in the meantime
 * $second = new ExecutionResult(ExecutionReason::Repeated, InvocationState::Succeeded, stored: true);
 * assert($tell($second) === 'Invoice 42 is paid.');
 * ```
 *
 * References: KC-AI-011-R05, R07; ADR-002.
 *
 * @experimental
 */
final readonly class ExecutionResult
{
    public function __construct(
        public ExecutionReason $reason,
        public ?InvocationState $state = null,
        public bool $stored = false,
        public mixed $result = null,
        public ?string $reference = null,
        public ?\Throwable $failure = null,
    ) {}
}
