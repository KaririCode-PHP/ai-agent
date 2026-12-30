<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Lifecycle;

/**
 * Query the next state for an established observation, without executing effects.
 *
 * A null answer refuses that state/observation combination. Escalation of
 * uncertainty preserves Unknown. Durable CAS and actual authority checks
 * belong to later slices; this query is not an execution permit.
 *
 * @internal
 */
final class InvocationLifecycle
{
    public function next(
        InvocationState $state,
        InvocationObservation $observation,
    ): ?InvocationState {
        return match ($state) {
            InvocationState::Proposed => $this->proposed($observation),
            InvocationState::Authorized => $this->authorized($observation),
            InvocationState::Running => $this->running($observation),
            InvocationState::Unknown => $this->unknown($observation),
            InvocationState::Succeeded, InvocationState::Failed, InvocationState::Denied,
            InvocationState::CancelledLocal, InvocationState::CancelledRemote => null,
        };
    }

    private function proposed(InvocationObservation $observation): ?InvocationState
    {
        return match ($observation) {
            InvocationObservation::AuthorizationVerified => InvocationState::Authorized,
            InvocationObservation::AuthorizationOrApprovalDenied => InvocationState::Denied,
            InvocationObservation::DispatchProvenAbsent => InvocationState::CancelledLocal,
            default => null,
        };
    }

    private function authorized(InvocationObservation $observation): ?InvocationState
    {
        return match ($observation) {
            InvocationObservation::AuthorizationOrApprovalDenied => InvocationState::Denied,
            InvocationObservation::DispatchProvenAbsent => InvocationState::CancelledLocal,
            InvocationObservation::DispatchIntentCommitted => InvocationState::Running,
            default => null,
        };
    }

    private function running(InvocationObservation $observation): ?InvocationState
    {
        return match ($observation) {
            InvocationObservation::CompletionVerified => InvocationState::Succeeded,
            InvocationObservation::FailureCertain => InvocationState::Failed,
            InvocationObservation::DispatchProvenAbsent => InvocationState::CancelledLocal,
            InvocationObservation::RemoteCancellationConfirmed => InvocationState::CancelledRemote,
            InvocationObservation::OutcomeUncertain => InvocationState::Unknown,
            default => null,
        };
    }

    private function unknown(InvocationObservation $observation): ?InvocationState
    {
        return match ($observation) {
            InvocationObservation::ReconciledSuccess => InvocationState::Succeeded,
            InvocationObservation::ReconciledAbsence => InvocationState::Failed,
            InvocationObservation::ReconciliationEscalated => InvocationState::Unknown,
            default => null,
        };
    }
}
