<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/**
 * A candidate change from one observed revision. The store must compare
 * the revision atomically again; no decision here commits storage.
 *
 * @internal
 */
final readonly class CheckpointProposal
{
    private function __construct(
        public CheckpointOutcome $outcome,
        public InvocationRevision $observedRevision,
        public ?InvocationCheckpoint $replacement,
    ) {}

    public static function prepared(InvocationRevision $observedRevision, InvocationCheckpoint $replacement): self
    {
        return new self(outcome: CheckpointOutcome::Prepared, observedRevision: $observedRevision, replacement: $replacement);
    }

    public static function conflict(InvocationRevision $revision): self
    {
        return new self(outcome: CheckpointOutcome::RevisionConflict, observedRevision: $revision, replacement: null);
    }

    public static function refused(InvocationRevision $revision): self
    {
        return new self(outcome: CheckpointOutcome::TransitionRefused, observedRevision: $revision, replacement: null);
    }

    public static function exhausted(InvocationRevision $revision): self
    {
        return new self(outcome: CheckpointOutcome::RevisionExhausted, observedRevision: $revision, replacement: null);
    }
}
