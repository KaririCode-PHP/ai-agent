<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

use KaririCode\AI\Agent\Lifecycle\InvocationLifecycle;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;

/**
 * One invocation as a worker knows it: what was proposed, and its state.
 *
 * Each change counts the revision, and each worker that takes the invocation
 * over counts the fence. A store writes the next record only when it still
 * holds the revision and the fence of this one.
 *
 * @internal
 */
final readonly class InvocationCheckpoint
{
    private function __construct(
        public InvocationIdentity $identity,
        public AuthorizationBinding $binding,
        public InvocationState $state,
        public int $revision,
        public int $fence,
    ) {}

    public static function proposed(InvocationIdentity $identity, AuthorizationBinding $binding): self
    {
        return new self(identity: $identity, binding: $binding, state: InvocationState::Proposed, revision: 0, fence: 1);
    }

    /** The same invocation, as a store keeps it. */
    public function stored(InvocationState $state, int $revision, int $fence): self
    {
        return new self(identity: $this->identity, binding: $this->binding, state: $state, revision: $revision, fence: $fence);
    }

    /** The record that follows a fact; null when the lifecycle does not allow it. */
    public function after(InvocationObservation $fact): ?self
    {
        $state = (new InvocationLifecycle())->next($this->state, $fact);

        return $state === null ? null : $this->stored(state: $state, revision: $this->revision + 1, fence: $this->fence);
    }

    /**
     * The record of a worker that takes the invocation over. It knows only that
     * nothing was sent, when nobody had claimed the dispatch, and otherwise
     * that nobody knows. A final state has no such record.
     */
    public function takenOver(): ?self
    {
        $next = $this->after(match ($this->state) {
            InvocationState::Running => InvocationObservation::OutcomeUncertain,
            InvocationState::Unknown => InvocationObservation::ReconciliationEscalated,
            default => InvocationObservation::DispatchProvenAbsent,
        });

        return $next?->stored(state: $next->state, revision: $next->revision, fence: $this->fence + 1);
    }
}
