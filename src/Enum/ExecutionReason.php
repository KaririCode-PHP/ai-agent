<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Enum;

/**
 * Why execute() answers as it does. Only after EffectRan did the call run the effect.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Enum\ExecutionReason;
 *
 * $status = static fn (ExecutionReason $reason): int => match ($reason) {
 *     ExecutionReason::EffectRan, ExecutionReason::Repeated => 200,
 *     ExecutionReason::Unauthenticated => 401,
 *     ExecutionReason::PolicyRefused, ExecutionReason::ContextChanged => 403,
 *     ExecutionReason::Conflict, ExecutionReason::Expired => 409,
 *     ExecutionReason::Unavailable, ExecutionReason::TakenOver => 503,
 * };
 *
 * assert($status(ExecutionReason::PolicyRefused) === 403);
 * ```
 *
 * References: KC-AI-011-R06, R07; INVOCATION_LIFECYCLE.md.
 *
 * @experimental
 */
enum ExecutionReason
{
    /** This call ran the effect. */
    case EffectRan;

    /** The same request came before, and the state is that of the invocation that holds its key. */
    case Repeated;

    /** Another request holds the key, or the invocation id or the attempt id is used. */
    case Conflict;

    /** The context has no authenticated person of a tenant. */
    case Unauthenticated;

    /** The person or the tenant of the context is not the one who asked any more. */
    case ContextChanged;

    /** The proposal expired, or the claim took as long as the effect may take. */
    case Expired;

    /** The policy refused it. */
    case PolicyRefused;

    /** The policy, the context, the clock or the store failed, so nobody could say yes. */
    case Unavailable;

    /** The call took longer than its lease, and another worker ended the invocation. */
    case TakenOver;
}
