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
        try {
            if (!$recheck->matches($binding)) {
                return PreDispatchDecision::BindingMismatch;
            }

            if (!$this->policy->allows($binding, ($this->now)())) {
                return PreDispatchDecision::PolicyDenied;
            }

            if (!$recheck->matches($binding)) {
                return PreDispatchDecision::BindingMismatch;
            }

            if (!$this->claim->claim($binding, $attemptKey)) {
                return PreDispatchDecision::AlreadyClaimed;
            }

            // A slow durable claim can cross expiry. Keep the receipt even
            // when the final context check refuses the external effect.
            return $recheck->matches($binding)
                ? PreDispatchDecision::Authorized
                : PreDispatchDecision::BindingMismatch;
        } catch (\Throwable) {
            return PreDispatchDecision::AuthorityUnavailable;
        }
    }
}
