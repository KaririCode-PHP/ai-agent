<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

/** Development proof outcomes only, not a production invocation API. */
enum ProofOutcome
{
    case Inserted;
    case Replayed;
    case Saved;
    case Delivered;
    case Conflict;
    case Denied;
    case Unconfirmed;
}
