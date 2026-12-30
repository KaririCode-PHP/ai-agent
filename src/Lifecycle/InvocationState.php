<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Lifecycle;

/**
 * The nine values of the invocation wire contract.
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
}
