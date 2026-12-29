<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Core;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Contract\AuthorizationPolicy;
use KaririCode\AI\Agent\Contract\CheckpointStore;
use KaririCode\AI\Agent\Enum\PreDispatchDecision;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\InvocationCheckpoint;

/**
 * Decides immediately before an effect whether it may run.
 *
 * 1. The live person, tenant, target, arguments and the clock have to fit what was approved.
 * 2. The policy is asked again: a permission can be withdrawn after the approval.
 * 3. The first comparison is repeated, because the policy takes time.
 * 4. The store claims the dispatch. Only one claim succeeds.
 * 5. The deadline and the comparison are checked once more, because the claim takes time too. A refusal here keeps the claim.
 *
 * A failure in any step refuses the effect.
 *
 * @internal
 */
final readonly class PreDispatchGate
{
    /** @param Closure(): DateTimeImmutable $now */
    public function __construct(
        private AuthorizationPolicy $policy,
        private CheckpointStore $store,
        private Closure $now,
    ) {}

    /** @phpstan-impure */
    public function authorize(InvocationCheckpoint $authorized, InvocationRecheck $recheck): PreDispatchDecision
    {
        try {
            return $this->refusal($authorized->binding, $recheck) ?? $this->dispatch($authorized, $recheck);
        } catch (\Throwable) {
            return PreDispatchDecision::AuthorityUnavailable;
        }
    }

    private function refusal(AuthorizationBinding $binding, InvocationRecheck $recheck): ?PreDispatchDecision
    {
        if (!$recheck->matches($binding)) {
            return PreDispatchDecision::BindingMismatch;
        }

        if (!$this->policy->allows($binding, ($this->now)())) {
            return PreDispatchDecision::PolicyDenied;
        }

        return $recheck->matches($binding) ? null : PreDispatchDecision::BindingMismatch;
    }

    private function dispatch(InvocationCheckpoint $authorized, InvocationRecheck $recheck): PreDispatchDecision
    {
        $dispatch = $this->store->claim($authorized);

        return match (true) {
            $dispatch === null => PreDispatchDecision::NotClaimed,
            ($this->now)() >= $dispatch->deadline => PreDispatchDecision::DeadlinePassed,
            !$recheck->matches($authorized->binding) => PreDispatchDecision::BindingMismatch,
            default => PreDispatchDecision::Authorized,
        };
    }
}
