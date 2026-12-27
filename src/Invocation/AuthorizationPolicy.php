<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

use DateTimeImmutable;

/**
 * Live policy and revocation port evaluated immediately before an effect dispatch (AI-004).
 *
 * Implementations delegate to the host's authoritative policy engine (e.g.
 * kariricode/authorization) and revocation store. Returning false or throwing
 * denies execution (fail-closed).
 *
 * @api
 */
interface AuthorizationPolicy
{
    public function allows(AuthorizationBinding $binding, DateTimeImmutable $at): bool;
}
