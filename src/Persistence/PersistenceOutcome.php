<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

/**
 * Outcome of an operational persistence command (AI-005).
 * Only Saved/Inserted confirm a new durable write.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
 *
 * $outcome = PersistenceOutcome::Unconfirmed;
 * $written = match ($outcome) {
 *     PersistenceOutcome::Inserted, PersistenceOutcome::Saved => true,
 *     default => false,
 * };
 *
 * assert(!$written);   // after an unconfirmed commit, load before doing anything else
 * ```
 *
 * References: KC-AI-011-R03, R05; ADR-AI-005.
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
