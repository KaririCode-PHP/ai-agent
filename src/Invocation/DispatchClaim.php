<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/**
 * Atomic single-dispatch fencing port preventing duplicate execution across
 * concurrent workers or replays (AI-004).
 *
 * Implementations MUST guarantee via durable CAS or unique-key insert that
 * at most one caller receives true for a given attempt key bound to a requestHash.
 *
 * @api
 */
interface DispatchClaim
{
    /** @phpstan-impure */
    public function claim(AuthorizationBinding $binding, string $attemptKey): bool;
}
