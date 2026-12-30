<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Contract;

use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;

/**
 * Asks the provider what happened to an effect whose outcome nobody knows.
 *
 * Recovery calls it, once in each pass. Look for the call with an id that the
 * effect sent along, such as the attempt id or the idempotency key, and compare
 * what the provider answers with the tenant and the target.
 *
 * Null means that there is no evidence yet: a timeout, an error, or a search
 * that finds nothing. A later pass then asks again. Say that it did not happen
 * only when the provider confirms that the call did not take effect and cannot
 * take effect any more, for example after it cancelled it.
 *
 * Preconditions: the call comes from a scheduler, so there is no authenticated
 * person. The person and the tenant are those of the stored record.
 *
 * Thread-safety: several workers may ask at the same time, and about the same
 * invocation when an answer takes longer than a lease.
 *
 * Side effects: reads from the provider and never repeats the effect. An
 * exception counts as no evidence.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Contract\ReconciliationAuthority;
 * use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
 * use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
 * use KaririCode\AI\Agent\ValueObject\InvocationProposal;
 * use KaririCode\AI\Agent\ValueObject\InvocationTarget;
 * use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;
 * use KaririCode\Contract\Security\Identity;
 *
 * // what the payment provider knows, by the attempt id that the effect sent along
 * $payments = ['attempt-1' => ['account' => 'acme', 'invoice' => 'invoice/42', 'receipt' => 'receipt-981']];
 * $authority = new class($payments) implements ReconciliationAuthority {
 *     public function __construct(private array $payments) {}
 *     public function lookup(InvocationIdentity $identity, AuthorizationBinding $binding): ?ReconciliationRecord
 *     {
 *         $payment = $this->payments[$identity->attemptId] ?? null;
 *         if ($payment === null || $payment['account'] !== $binding->tenantId || $payment['invoice'] !== $binding->target->resource) {
 *             return null;
 *         }
 *
 *         return ReconciliationRecord::happened($payment['receipt']);
 *     }
 * };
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
 * $identity = InvocationIdentity::from(
 *     invocationId: 'inv-1',
 *     correlationId: 'question-7',
 *     idempotencyKey: 'invoice-42-42-42-42',
 *     attemptId: 'attempt-1',
 * );
 * $pay = static fn (string $invoice) => AuthorizationBinding::of($ana, InvocationProposal::from(
 *     identity: $identity,
 *     target: InvocationTarget::from(action: 'invoice.pay', resource: $invoice, tool: 'billing.pay_invoice'),
 *     arguments: [],
 *     expiresAt: new DateTimeImmutable('+5 minutes'),
 * ));
 *
 * assert($authority->lookup($identity, $pay('invoice/42'))?->reference === 'receipt-981');
 * assert($authority->lookup($identity, $pay('invoice/43')) === null);
 * ```
 *
 * References: KC-AI-011-R05, R10; INVOCATION_LIFECYCLE.md, "Recovery" and "Evidence".
 *
 * @experimental
 */
interface ReconciliationAuthority
{
    public function lookup(InvocationIdentity $identity, AuthorizationBinding $binding): ?ReconciliationRecord;
}
