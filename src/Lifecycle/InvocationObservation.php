<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Lifecycle;

/**
 * Facts classified by a trusted caller, never a wire representation of model output.
 *
 * A case names an already established condition; selecting a case does not
 * establish that condition. There is no dispatch or evidence verifier in this
 * internal policy slice.
 *
 * @internal
 */
enum InvocationObservation
{
    case AuthorizationVerified;
    case AuthorizationOrApprovalDenied;
    case DispatchProvenAbsent;
    case DispatchIntentCommitted;
    case CompletionVerified;
    case FailureCertain;
    case RemoteCancellationConfirmed;
    case OutcomeUncertain;
    case ReconciledSuccess;
    case ReconciledAbsence;
    case ReconciliationEscalated;
}
