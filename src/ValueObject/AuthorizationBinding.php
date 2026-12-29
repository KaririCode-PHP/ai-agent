<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use DateTimeImmutable;
use KaririCode\AI\Agent\Core\InvocationText;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;

/**
 * Binds an intent to an authenticated context and an expiry, for comparison
 * before an effect. Capturing or matching a binding is NOT an authorization
 * decision: the execution host must reevaluate its actual policy and approval.
 *
 * This narrow profile uses the verified tenant_id claim of Contract Identity.
 * Missing, ambiguous or anonymous context refuses capture.
 *
 * @internal
 */
final readonly class AuthorizationBinding
{
    private function __construct(
        public string $actorId,
        public string $tenantId,
        public InvocationTarget $target,
        public DateTimeImmutable $expiresAt,
    ) {}

    public static function capture(
        ContextStorage $context,
        InvocationTarget $target,
        DateTimeImmutable $expiresAt,
        DateTimeImmutable $at,
    ): ?self {
        $identity = $context->find(Identity::class);
        if ($identity === null || $identity->isAnonymous() || $at >= $expiresAt) {
            return null;
        }

        $tenant = $identity->claim('tenant_id');
        if (!\is_string($tenant)) {
            return null;
        }

        return self::restore(actorId: $identity->subject, tenantId: $tenant, target: $target, expiresAt: $expiresAt);
    }

    /** The binding as a store kept it. Its expiry may have passed, and it says nothing about who is there now. */
    public static function restore(string $actorId, string $tenantId, InvocationTarget $target, DateTimeImmutable $expiresAt): ?self
    {
        return InvocationText::isBounded($actorId, 128) && InvocationText::isBounded($tenantId, 128)
            ? new self(actorId: $actorId, tenantId: $tenantId, target: $target, expiresAt: $expiresAt)
            : null;
    }

    public function matchesContext(
        ContextStorage $context,
        InvocationTarget $target,
        DateTimeImmutable $at,
    ): bool {
        $fresh = self::capture(
            context: $context,
            target: $target,
            expiresAt: $this->expiresAt,
            at: $at,
        );

        return $fresh !== null && $this->sameRequest($fresh);
    }

    public function sameRequest(self $other): bool
    {
        return $this->actorId === $other->actorId
            && $this->tenantId === $other->tenantId
            && $this->target->equals($other->target);
    }
}
