<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Contract;

use DateTimeImmutable;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;

/**
 * Live policy and revocation port evaluated immediately before an effect dispatch (AI-004).
 *
 * Implementations delegate to the host's authoritative policy engine (e.g.
 * kariricode/authorization) and revocation store. Returning false or throwing
 * denies execution (fail-closed).
 *
 * Preconditions: the binding was captured from the authenticated context.
 *
 * Thread-safety: an implementation reads live policy and revocations on every
 * call.
 *
 * Side effects: none on the effect; returning false or throwing denies it.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Contract\AuthorizationPolicy;
 * use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
 * use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
 * use KaririCode\AI\Agent\ValueObject\InvocationProposal;
 * use KaririCode\AI\Agent\ValueObject\InvocationTarget;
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
 * $now = static fn () => new DateTimeImmutable('2026-12-28 12:00:00');
 * $binding = AuthorizationBinding::of($ana, InvocationProposal::from(
 *     identity: InvocationIdentity::from(
 *         invocationId: 'inv-1',
 *         correlationId: 'question-7',
 *         idempotencyKey: 'refund-42-42-42-42',
 *         attemptId: 'attempt-1',
 *     ),
 *     target: InvocationTarget::from(action: 'refund', resource: 'order/42', tool: 'refund_order'),
 *     arguments: ['cents' => 990],
 *     expiresAt: $now()->modify('+5 minutes'),
 * ));
 * assert($binding !== null);
 *
 * // refunds are open to the tenant acme until the binding expires
 * $policy = new class implements AuthorizationPolicy {
 *     public function allows(AuthorizationBinding $binding, DateTimeImmutable $at): bool
 *     {
 *         return $binding->tenantId === 'acme' && $at < $binding->expiresAt;
 *     }
 * };
 *
 * assert($policy->allows($binding, $now()));
 * assert(!$policy->allows($binding, $now()->modify('+1 hour')));
 * ```
 *
 * References: KC-AI-011-R04, R06.
 *
 * @api
 */
interface AuthorizationPolicy
{
    public function allows(AuthorizationBinding $binding, DateTimeImmutable $at): bool;
}
