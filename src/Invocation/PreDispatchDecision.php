<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/**
 * Disposition returned by PreDispatchGate immediately before effect dispatch (AI-004).
 * Only Authorized permits a single dispatch attempt.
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
