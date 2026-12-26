<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

use DateTimeImmutable;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;
use KaririCode\Serializer\Core\CanonicalJson;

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
    public string $requestHash;

    private function __construct(
        public string $actorId,
        public string $tenantId,
        public InvocationTarget $target,
        public DateTimeImmutable $expiresAt,
    ) {
        $this->requestHash = self::digest(actor: $actorId, tenant: $tenantId, target: $target);
    }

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

        $actor = $identity->subject;
        $tenant = $identity->claim('tenant_id');
        if (!\is_string($tenant) || !InvocationText::isBounded($actor, 128) || !InvocationText::isBounded($tenant, 128)) {
            return null;
        }

        return new self(
            actorId: $actor,
            tenantId: $tenant,
            target: $target,
            expiresAt: $expiresAt,
        );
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

    private static function digest(string $actor, string $tenant, InvocationTarget $target): string
    {
        return hash('sha256', CanonicalJson::of([
            'actor_id' => $actor,
            'tenant_id' => $tenant,
            'action' => $target->action,
            'resource' => $target->resource,
            'tool' => $target->tool,
            'arguments_digest' => $target->argumentsDigest,
        ]));
    }
}
