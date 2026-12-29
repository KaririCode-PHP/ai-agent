<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Enum;

/**
 * What is known about an invocation.
 *
 * Its value is what the store writes. docs/architecture/INVOCATION_LIFECYCLE.md
 * says who may change a state, and when.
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
 * use KaririCode\AI\Agent\Enum\InvocationState;
 *
 * // nothing changes a paid invoice any more
 * assert(InvocationState::Succeeded->isTerminal());
 *
 * // these two may have been paid, so do not pay again
 * assert(!InvocationState::Running->isTerminal() && !InvocationState::Unknown->isTerminal());
 * ```
 *
 * References: KC-AI-011-R01; ADR-002; INVOCATION_LIFECYCLE.md.
 *
 * @experimental
 */
enum InvocationState: string
{
    /** The request is stored, and nothing was decided yet. */
    case Proposed = 'proposed';

    /** The policy allowed it, and nothing was sent yet. */
    case Authorized = 'authorized';

    /** A worker runs the effect, or died while it did. */
    case Running = 'running';

    /** The effect happened. */
    case Succeeded = 'succeeded';

    /** The effect did not happen, and it cannot happen any more. */
    case Failed = 'failed';

    /** The policy refused it, and nothing was sent. */
    case Denied = 'denied';

    /** It ended before anything was sent. */
    case CancelledLocal = 'cancelled_local';

    /** The provider confirmed that it cancelled the call. */
    case CancelledRemote = 'cancelled_remote';

    /** Nobody knows whether the effect happened. Only evidence ends it. */
    case Unknown = 'unknown';

    /** Whether nothing changes it any more. */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::Denied,
            self::CancelledLocal, self::CancelledRemote => true,
            self::Proposed, self::Authorized, self::Running, self::Unknown => false,
        };
    }

    /**
     * Whether this state can follow. The document says who may make the change.
     *
     * @internal
     */
    public function canBecome(self $next): bool
    {
        return \in_array($next, match ($this) {
            self::Proposed => [self::Authorized, self::Denied, self::CancelledLocal],
            self::Authorized => [self::Running, self::CancelledLocal],
            self::Running => [self::Succeeded, self::Failed, self::Denied, self::CancelledLocal, self::CancelledRemote, self::Unknown],
            self::Unknown => [self::Unknown, self::Succeeded, self::Failed],
            self::Succeeded, self::Failed, self::Denied, self::CancelledLocal, self::CancelledRemote => [],
        }, true);
    }
}
