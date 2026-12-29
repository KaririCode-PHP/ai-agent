<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Lifecycle;

/**
 * A fact about an invocation that its worker established. A case names the
 * fact and does not prove it.
 *
 * @internal
 */
enum InvocationObservation
{
    /** The policy allows the request. */
    case AuthorizationVerified;

    /** The policy refuses the request. */
    case AuthorizationDenied;

    /** The effect was not called, and with this fact it never will be. */
    case DispatchProvenAbsent;

    /** This worker alone may run the effect now. */
    case DispatchClaimed;

    /** The effect returned and says that it happened. */
    case CompletionVerified;

    /** The effect returned and says that it did not happen and cannot happen any more. */
    case FailureCertain;

    /** The provider confirmed that it cancelled the call. */
    case RemoteCancellationConfirmed;

    /** Nobody knows whether the effect happened. */
    case OutcomeUncertain;

    /** Evidence says that the effect happened. */
    case ReconciledSuccess;

    /** Evidence says that the effect did not happen and cannot happen any more. */
    case ReconciledAbsence;

    /** Another worker takes its turn to ask for evidence. */
    case ReconciliationEscalated;
}
