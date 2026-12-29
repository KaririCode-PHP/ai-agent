<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/**
 * What the gate decided. Only Authorized lets the effect run, and only once.
 *
 * @internal
 */
enum PreDispatchDecision
{
    case Authorized;

    /** The person, the tenant, the target or the arguments are not the approved ones, or the authorization expired. */
    case BindingMismatch;

    /** The policy refuses the request now. */
    case PolicyDenied;

    /** The policy, the clock or the store failed, so nobody can say yes. */
    case AuthorityUnavailable;

    /** This worker does not hold the invocation, or the dispatch was claimed before. */
    case NotClaimed;

    /** The claim took as long as the effect may take. */
    case DeadlinePassed;
}
