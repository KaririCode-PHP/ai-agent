<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

/**
 * Outcome of an operational persistence command (AI-005).
 * Only Saved/Inserted confirm a new durable write.
 *
 * @api
 */
enum PersistenceOutcome
{
    case Inserted;
    case Saved;
    case Replayed;
    case Conflict;
    case Denied;
    case Unconfirmed;
}
