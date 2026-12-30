<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Enum;

/**
 * What failed around an invocation.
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
 * use KaririCode\AI\Agent\Enum\Disruption;
 *
 * // money may have moved, so somebody looks at it today
 * $isUrgent = static fn (Disruption $reason): bool => match ($reason) {
 *     Disruption::EffectFailed, Disruption::EndNotStored, Disruption::EvidenceRefused => true,
 *     Disruption::CheckFailed, Disruption::AuthorityFailed => false,
 * };
 *
 * assert($isUrgent(Disruption::EndNotStored) && !$isUrgent(Disruption::CheckFailed));
 * ```
 *
 * References: KC-AI-011-R06; INVOCATION_LIFECYCLE.md, "What the application learns about failures".
 *
 * @experimental
 */
enum Disruption
{
    /** The context, the policy, the clock or the store failed before the effect, which did not run. */
    case CheckFailed;

    /** The effect threw an exception or returned something else, or the clock failed after it. Nobody knows what it did. */
    case EffectFailed;

    /** The effect ran, and the store does not hold its end: another worker took over, or the store failed. */
    case EndNotStored;

    /** The authority threw an exception, so recovery has no evidence yet. */
    case AuthorityFailed;

    /** The authority named a reference of another invocation, or one that contradicts what is stored. */
    case EvidenceRefused;
}
