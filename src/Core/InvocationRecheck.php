<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Core;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\InvocationProposal;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;

/**
 * Transient trusted-call parameter object, not a checkpoint or policy grant.
 * Reads the current authenticated context rather than keeping a principal.
 *
 * @internal
 */
final readonly class InvocationRecheck
{
    /** @param Closure(): DateTimeImmutable $now Bound to the trusted host clock. */
    public function __construct(
        private ContextStorage $context,
        private InvocationProposal $proposal,
        private Closure $now,
    ) {}

    /**
     * Reads the live context and host clock on every call.
     *
     * @phpstan-impure
     */
    public function matches(AuthorizationBinding $binding): bool
    {
        $person = $this->context->find(Identity::class);
        $live = $person === null ? null : AuthorizationBinding::of($person, $this->proposal);

        return $live !== null && $binding->sameRequest($live) && ($this->now)() < $binding->expiresAt;
    }
}
