<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

/**
 * What a store did with a proposal or with evidence.
 *
 * @internal
 */
enum PersistenceOutcome
{
    /** The proposal is stored, and this worker holds it. */
    case Inserted;

    /** The evidence ended the invocation. */
    case Saved;

    /** The store already has it: the same request holds the key. */
    case Replayed;

    /** The store holds something else, and it did not change. */
    case Conflict;
}
