<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use DateTimeImmutable;
use KaririCode\AI\Agent\Core\InvocationText;
use KaririCode\Contract\Security\Identity;

/**
 * What an authorization is bound to: who asks, in which tenant, for what, with which arguments, and until when.
 *
 * It is not a permission. The arguments are there as the digest of a proposal,
 * and the store keeps no more of them.
 *
 * Preconditions: the identity is authenticated. Its subject and its claim
 * tenant_id have 1 to 128 characters in UTF-8, none of them a control
 * character. An anonymous identity and another text give null.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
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
 * $proposal = InvocationProposal::from(
 *     identity: InvocationIdentity::from(
 *         invocationId: 'inv-1',
 *         correlationId: 'question-7',
 *         idempotencyKey: 'invoice-42-42-42-42',
 *         attemptId: 'attempt-1',
 *     ),
 *     target: InvocationTarget::from(action: 'invoice.pay', resource: 'invoice/42', tool: 'billing.pay_invoice'),
 *     arguments: ['invoice' => '42'],
 *     expiresAt: new DateTimeImmutable('+5 minutes'),
 * );
 *
 * $binding = AuthorizationBinding::of($ana, $proposal);
 * assert($binding?->actorId === 'ana' && $binding->tenantId === 'acme');
 * assert($binding->argumentsDigest === $proposal->argumentsDigest);
 * ```
 *
 * References: KC-AI-011-R06, R10.
 *
 * @experimental
 */
final readonly class AuthorizationBinding
{
    private function __construct(
        public string $actorId,
        public string $tenantId,
        public InvocationTarget $target,
        public string $argumentsDigest,
        public DateTimeImmutable $expiresAt,
    ) {}

    public static function of(Identity $person, InvocationProposal $proposal): ?self
    {
        $tenant = $person->claim('tenant_id');
        if (!\is_string($tenant) || $person->isAnonymous() || !InvocationText::isBounded($tenant, 128) || !InvocationText::isBounded($person->subject, 128)) {
            return null;
        }

        return new self(
            actorId: $person->subject,
            tenantId: $tenant,
            target: $proposal->target,
            argumentsDigest: $proposal->argumentsDigest,
            expiresAt: $proposal->expiresAt,
        );
    }

    /** Whether both are bound to the same person, tenant, target and arguments. A new expiry does not make another request. */
    public function sameRequest(self $other): bool
    {
        return $this->actorId === $other->actorId
            && $this->tenantId === $other->tenantId
            && $this->target->equals($other->target)
            && $this->argumentsDigest === $other->argumentsDigest;
    }
}
