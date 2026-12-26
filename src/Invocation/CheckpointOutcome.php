<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/** A proposed checkpoint change, never a claim that it was persisted. @internal */
enum CheckpointOutcome
{
    case Prepared;
    case RevisionConflict;
    case TransitionRefused;
    case RevisionExhausted;
}
