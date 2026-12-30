<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Contract;

use KaririCode\AI\Agent\ValueObject\InvocationProposal;
use KaririCode\Contract\Security\Identity;

/**
 * Decides whether a person may have an effect that a model proposed.
 *
 * It is asked twice in one call: before the approval is stored, and again just
 * before the effect, because a permission can be withdrawn in between. It sees
 * the arguments that the effect will get. With `kariricode/authorization` it is
 * one line: `$authorizer->can($person, $proposal->target->action,
 * $proposal->target->resource, $proposal->arguments)`. A resource has the form
 * `type#id` there, for example `invoice#42`; it refuses another form.
 *
 * Preconditions: the person comes from the authenticated context, and the
 * tenant is the claim tenant_id of that person. What a model wrote is in the
 * proposal, so check the resource and the arguments against that tenant.
 *
 * Thread-safety: an implementation reads the permissions as they are now, and
 * keeps no answer.
 *
 * Side effects: none on the effect. An exception refuses it, as false does.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Contract\AuthorizationPolicy;
 * use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
 * use KaririCode\AI\Agent\ValueObject\InvocationProposal;
 * use KaririCode\AI\Agent\ValueObject\InvocationTarget;
 * use KaririCode\Contract\Security\Identity;
 *
 * $ana = new class implements Identity {
 *     public string $subject = 'ana';
 *     public array $roles = ['accountant'], $scopes = [], $claims = ['tenant_id' => 'acme'];
 *     public function hasRole(string $role): bool { return in_array($role, $this->roles, true); }
 *     public function hasScope(string $scope): bool { return false; }
 *     public function hasAnyRole(string ...$roles): bool { return false; }
 *     public function hasAllScopes(string ...$scopes): bool { return false; }
 *     public function claim(string $key, mixed $default = null): mixed
 *     {
 *         return $this->claims[$key] ?? $default;
 *     }
 *     public function isAnonymous(): bool { return false; }
 * };
 * $pay = static fn (int $cents) => InvocationProposal::from(
 *     identity: InvocationIdentity::from(
 *         invocationId: 'inv-1',
 *         correlationId: 'question-7',
 *         idempotencyKey: 'invoice-42-42-42-42',
 *         attemptId: 'attempt-1',
 *     ),
 *     target: InvocationTarget::from(action: 'invoice.pay', resource: 'invoice/42', tool: 'billing.pay_invoice'),
 *     arguments: ['invoice' => '42', 'cents' => $cents],
 *     expiresAt: new DateTimeImmutable('+5 minutes'),
 * );
 *
 * // an accountant pays invoices up to 500.00
 * $policy = new class implements AuthorizationPolicy {
 *     public function allows(Identity $person, InvocationProposal $proposal): bool
 *     {
 *         $cents = $proposal->arguments['cents'] ?? null;
 *
 *         return $person->hasRole('accountant') && $proposal->target->action === 'invoice.pay'
 *             && is_int($cents) && $cents <= 50_000;
 *     }
 * };
 *
 * assert($policy->allows($ana, $pay(9_900)));
 * assert(!$policy->allows($ana, $pay(990_000)));
 * ```
 *
 * References: KC-AI-011-R06; ADR-002.
 *
 * @experimental
 */
interface AuthorizationPolicy
{
    public function allows(Identity $person, InvocationProposal $proposal): bool;
}
