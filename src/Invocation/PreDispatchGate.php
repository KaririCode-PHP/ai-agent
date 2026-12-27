<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

use Closure;
use DateTimeImmutable;

/**
 * Mandatory pre-dispatch authorization revalidation gate (AI-004).
 *
 * Prior approval or an earlier AuthorizationBinding is never sufficient to dispatch:
 * 1. Re-verifies authenticated context, tenant, tool, action, resource, arguments
 *    digest, and expiry against the trusted clock via InvocationRecheck.
 * 2. Re-queries the live AuthorizationPolicy (including revocations and policy updates).
 * 3. Acquires an atomic single-use DispatchClaim bound to the requestHash to fence
 *    against TOCTOU races, concurrent workers, and replays.
 *
 * Any exception from the policy or claim authority fails closed to AuthorityUnavailable.
 *
 * @api
 */
final readonly class PreDispatchGate
{
    /** @param Closure(): DateTimeImmutable $now Bound to the trusted host clock. */
    public function __construct(
        private AuthorizationPolicy $policy,
        private DispatchClaim $claim,
        private Closure $now,
    ) {}

    /** @phpstan-impure */
    public function authorize(
        AuthorizationBinding $binding,
        InvocationRecheck $recheck,
        string $attemptKey,
    ): PreDispatchDecision {
        if (!$recheck->matches($binding)) {
            return PreDispatchDecision::BindingMismatch;
        }

        $policyDecision = $this->evaluatePolicy($binding);
        if (PreDispatchDecision::Authorized !== $policyDecision) {
            return $policyDecision;
        }

        return $this->acquireClaim($binding, $attemptKey);
    }

    private function evaluatePolicy(AuthorizationBinding $binding): PreDispatchDecision
    {
        try {
            return $this->policy->allows($binding, ($this->now)())
                ? PreDispatchDecision::Authorized
                : PreDispatchDecision::PolicyDenied;
        } catch (\Throwable) {
            return PreDispatchDecision::AuthorityUnavailable;
        }
    }

    private function acquireClaim(AuthorizationBinding $binding, string $attemptKey): PreDispatchDecision
    {
        try {
            return $this->claim->claim($binding, $attemptKey)
                ? PreDispatchDecision::Authorized
                : PreDispatchDecision::AlreadyClaimed;
        } catch (\Throwable) {
            return PreDispatchDecision::AuthorityUnavailable;
        }
    }
}
