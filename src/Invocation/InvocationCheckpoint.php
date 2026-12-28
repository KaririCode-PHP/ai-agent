<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

use KaririCode\AI\Agent\Lifecycle\InvocationLifecycle;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;

/**
 * An immutable invocation checkpoint candidate. No storage, dispatch, or
 * authorization service is called here. A persistence adapter must later
 * compare-and-swap the tenant-scoped durable revision and prevent duplicate
 * key insertion before an external effect.
 *
 * @internal
 */
final readonly class InvocationCheckpoint
{
    private function __construct(
        public InvocationIdentity $identity,
        public AuthorizationBinding $binding,
        public InvocationState $state,
        public InvocationRevision $revision,
    ) {}

    public static function proposed(InvocationIdentity $identity, AuthorizationBinding $binding): self
    {
        return new self(
            identity: $identity,
            binding: $binding,
            state: InvocationState::Proposed,
            revision: InvocationRevision::initial(),
        );
    }

    /** Trusted storage projection only. Never an authorization or dispatch grant. */
    public function restore(InvocationState $state, InvocationRevision $revision): ?self
    {
        $n = $revision->value;
        $reachable = match ($state) {
            InvocationState::Proposed => $n === 0,
            InvocationState::Authorized => $n === 1,
            InvocationState::Running => $n === 2,
            InvocationState::Denied => $n === 1 || $n === 2,
            InvocationState::CancelledLocal => $n >= 1 && $n <= 3,
            InvocationState::CancelledRemote => $n === 3,
            InvocationState::Unknown, InvocationState::Succeeded, InvocationState::Failed => $n >= 3,
        };

        return $reachable ? $this->withTransition($state, $revision) : null;
    }

    public function compareReplay(string $key, AuthorizationBinding $candidate): ReplayDisposition
    {
        if ($this->binding->tenantId !== $candidate->tenantId || $this->identity->idempotencyKey !== $key) {
            return ReplayDisposition::DifferentKey;
        }

        return $this->binding->sameRequest($candidate)
            ? ReplayDisposition::IdenticalRequest
            : ReplayDisposition::ConflictingRequest;
    }

    /**
     * Classify a trusted observation and prepare a new record. This is only a
     * local revision check; a second process may observe the same revision.
     * The future adapter must atomically enforce the revision at commit.
     */
    public function prepare(
        InvocationRevision $expectedRevision,
        InvocationObservation $observation,
        InvocationLifecycle $lifecycle,
        ?InvocationRecheck $recheck = null,
    ): CheckpointProposal {
        if ($this->revision->value !== $expectedRevision->value) {
            return CheckpointProposal::conflict($this->revision);
        }

        if (!$this->hasRequiredBinding($observation, $recheck)) {
            return CheckpointProposal::refused($this->revision);
        }

        $state = $lifecycle->next($this->state, $observation);
        if ($state === null) {
            return CheckpointProposal::refused($this->revision);
        }

        $revision = $this->revision->next();
        if ($revision === null) {
            return CheckpointProposal::exhausted($this->revision);
        }

        return CheckpointProposal::prepared($this->revision, $this->withTransition($state, $revision));
    }

    private function hasRequiredBinding(InvocationObservation $observation, ?InvocationRecheck $recheck): bool
    {
        return match ($observation) {
            InvocationObservation::AuthorizationVerified, InvocationObservation::DispatchIntentCommitted
                => $recheck !== null && $recheck->matches($this->binding),
            default => true,
        };
    }

    private function withTransition(InvocationState $state, InvocationRevision $revision): self
    {
        return new self(
            identity: $this->identity,
            binding: $this->binding,
            state: $state,
            revision: $revision,
        );
    }
}
