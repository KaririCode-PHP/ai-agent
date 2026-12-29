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
 * Preconditions: call it immediately before the effect; $now reads the trusted
 * host clock.
 *
 * Thread-safety: as safe as its policy and its claim.
 *
 * Side effects: claims the attempt when the decision is Authorized; a late
 * expiry keeps the claim.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
 * use KaririCode\AI\Agent\Invocation\AuthorizationPolicy;
 * use KaririCode\AI\Agent\Invocation\DispatchClaim;
 * use KaririCode\AI\Agent\Invocation\InvocationRecheck;
 * use KaririCode\AI\Agent\Invocation\InvocationTarget;
 * use KaririCode\AI\Agent\Invocation\PreDispatchDecision;
 * use KaririCode\AI\Agent\Invocation\PreDispatchGate;
 * use KaririCode\Contract\Context\ContextStorage;
 * use KaririCode\Contract\Security\Identity;
 *
 * $ana = new class implements Identity {
 *     public string $subject = 'ana';
 *     public array $roles = [], $scopes = [], $claims = ['tenant_id' => 'acme'];
 *     public function hasRole(string $role): bool { return false; }
 *     public function hasScope(string $scope): bool { return false; }
 *     public function hasAnyRole(string ...$roles): bool { return false; }
 *     public function hasAllScopes(string ...$scopes): bool { return false; }
 *     public function claim(string $key, mixed $default = null): mixed
 *     {
 *         return $this->claims[$key] ?? $default;
 *     }
 *     public function isAnonymous(): bool { return false; }
 * };
 * $context = new class implements ContextStorage {
 *     private array $values = [];
 *     public function store(string $type, object $value): void { $this->values[$type] = $value; }
 *     public function find(string $type): ?object { return $this->values[$type] ?? null; }
 *     public function clear(): void { $this->values = []; }
 * };
 * $context->store(Identity::class, $ana);
 *
 * $now = static fn () => new DateTimeImmutable('2026-12-28 12:00:00');
 * $digest = hash('sha256', '{"cents":990}');
 * $target = InvocationTarget::fromDigest('refund', 'order/42', 'refund_order', $digest);
 * $binding = AuthorizationBinding::capture($context, $target, $now()->modify('+5 minutes'), $now());
 * assert($binding !== null);
 *
 * // in production: a unique-key insert, so that two workers cannot both win
 * $claim = new class implements DispatchClaim {
 *     private array $taken = [];
 *     public function claim(AuthorizationBinding $binding, string $attemptKey): bool
 *     {
 *         $key = "$binding->requestHash/$attemptKey";
 *         return isset($this->taken[$key]) ? false : $this->taken[$key] = true;
 *     }
 * };
 * $policy = new class implements AuthorizationPolicy {
 *     public function allows(AuthorizationBinding $binding, DateTimeImmutable $at): bool
 *     {
 *         return true;
 *     }
 * };
 * $gate = new PreDispatchGate($policy, $claim, $now);
 * $recheck = new InvocationRecheck($context, $target, $now);
 *
 * $first = $gate->authorize($binding, $recheck, 'attempt-1');
 * $second = $gate->authorize($binding, $recheck, 'attempt-1');
 * assert($first === PreDispatchDecision::Authorized);
 * assert($second === PreDispatchDecision::AlreadyClaimed);
 * ```
 *
 * References: KC-AI-011-R04, R06, R07.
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

            // A slow durable claim can cross expiry. The attempt stays claimed
            // even when the final context check refuses the external effect.
            return $recheck->matches($binding)
                ? PreDispatchDecision::Authorized
                : PreDispatchDecision::BindingMismatch;
        } catch (\Throwable) {
            return PreDispatchDecision::AuthorityUnavailable;
        }
    }
}
