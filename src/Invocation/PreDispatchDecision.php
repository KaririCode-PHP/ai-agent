<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/**
 * Disposition returned by PreDispatchGate immediately before effect dispatch (AI-004).
 * Only Authorized permits a single dispatch attempt.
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
 * use KaririCode\AI\Agent\Invocation\PreDispatchDecision;
 *
 * $decision = PreDispatchDecision::AlreadyClaimed;
 * $dispatch = match ($decision) {
 *     PreDispatchDecision::Authorized => true,
 *     default => false,   // every other case forbids the effect
 * };
 *
 * assert(!$dispatch);
 * ```
 *
 * References: KC-AI-011-R04, R06.
 *
 * @api
 */
enum PreDispatchDecision
{
    case Authorized;
    case BindingMismatch;
    case PolicyDenied;
    case AuthorityUnavailable;
    case AlreadyClaimed;
}
