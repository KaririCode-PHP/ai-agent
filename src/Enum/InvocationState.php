<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Enum;

/**
 * What is known about an invocation. docs/architecture/INVOCATION_LIFECYCLE.md says what each state means.
 *
 * @internal
 */
enum InvocationState: string
{
    case Proposed = 'proposed';
    case Authorized = 'authorized';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Denied = 'denied';
    case CancelledLocal = 'cancelled_local';
    case CancelledRemote = 'cancelled_remote';
    case Unknown = 'unknown';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::Denied,
            self::CancelledLocal, self::CancelledRemote => true,
            self::Proposed, self::Authorized, self::Running, self::Unknown => false,
        };
    }

    /** Whether this state can follow. The document says who may make the change. */
    public function canBecome(self $next): bool
    {
        return \in_array($next, match ($this) {
            self::Proposed => [self::Authorized, self::Denied, self::CancelledLocal],
            self::Authorized => [self::Running, self::Denied, self::CancelledLocal],
            self::Running => [self::Succeeded, self::Failed, self::CancelledLocal, self::CancelledRemote, self::Unknown],
            self::Unknown => [self::Unknown, self::Succeeded, self::Failed],
            self::Succeeded, self::Failed, self::Denied, self::CancelledLocal, self::CancelledRemote => [],
        }, true);
    }
}
