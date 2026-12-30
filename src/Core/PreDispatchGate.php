<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Core;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Contract\AuthorizationPolicy;
use KaririCode\AI\Agent\Enum\ExecutionReason;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\InvocationProposal;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;

/**
 * Says whether the effect of one call may run now.
 *
 * It remembers who asked and compares that with the live context each time.
 * What fails here is an exception, and the executor makes a refusal of it.
 *
 * @internal
 */
final readonly class PreDispatchGate
{
    private function __construct(
        public AuthorizationBinding $approved,
        private ContextStorage $context,
        private InvocationProposal $proposal,
        private AuthorizationPolicy $policy,
        private Closure $now,
    ) {}

    /**
     * The gate for the person of the context; null when nobody of a tenant is there.
     *
     * @param Closure(): DateTimeImmutable $now
     */
    public static function open(ContextStorage $context, InvocationProposal $proposal, AuthorizationPolicy $policy, Closure $now): ?self
    {
        $person = $context->find(Identity::class);
        $binding = $person === null ? null : AuthorizationBinding::of($person, $proposal);

        return $binding === null ? null : new self(approved: $binding, context: $context, proposal: $proposal, policy: $policy, now: $now);
    }

    /**
     * Why the effect must not run; null when it may. The comparison comes twice, because the policy takes time.
     *
     * @phpstan-impure
     */
    public function refusal(): ?ExecutionReason
    {
        $person = $this->context->find(Identity::class);

        return match (true) {
            $person === null || !$this->isApproved($person) => ExecutionReason::ContextChanged,
            $this->isOver() => ExecutionReason::Expired,
            !$this->policy->allows($person, $this->proposal) => ExecutionReason::PolicyRefused,
            default => $this->mismatch(),
        };
    }

    /**
     * Why the request does not fit the context and the clock any more; null when it does.
     *
     * @phpstan-impure
     */
    private function mismatch(): ?ExecutionReason
    {
        $person = $this->context->find(Identity::class);

        return match (true) {
            $person === null || !$this->isApproved($person) => ExecutionReason::ContextChanged,
            $this->isOver() => ExecutionReason::Expired,
            default => null,
        };
    }

    private function isApproved(Identity $person): bool
    {
        $live = AuthorizationBinding::of($person, $this->proposal);

        return $live !== null && $this->approved->sameRequest($live);
    }

    private function isOver(): bool
    {
        return ($this->now)() >= $this->proposal->expiresAt;
    }
}
