<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Core;

use KaririCode\AI\Agent\Enum\InvocationObservation;
use KaririCode\AI\Agent\Enum\InvocationState;

/**
 * Which state follows a fact. Null refuses the fact in that state. The answer
 * says nothing about who may write the change: the store decides that.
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
            InvocationObservation::AuthorizationDenied => InvocationState::Denied,
            InvocationObservation::DispatchProvenAbsent => InvocationState::CancelledLocal,
            default => null,
        };
    }

    private function authorized(InvocationObservation $observation): ?InvocationState
    {
        return match ($observation) {
            InvocationObservation::AuthorizationDenied => InvocationState::Denied,
            InvocationObservation::DispatchProvenAbsent => InvocationState::CancelledLocal,
            InvocationObservation::DispatchClaimed => InvocationState::Running,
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
