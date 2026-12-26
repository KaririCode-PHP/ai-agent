<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

use DateTimeImmutable;
use KaririCode\Contract\Context\ContextStorage;

/**
 * Transient trusted-call parameter object, not a checkpoint or policy grant.
 * Reads the current authenticated context rather than keeping a principal.
 *
 * @internal
 */
final readonly class InvocationRecheck
{
    public function __construct(
        private ContextStorage $context,
        private InvocationTarget $target,
        private DateTimeImmutable $at,
    ) {}

    public function matches(AuthorizationBinding $binding): bool
    {
        return $binding->matchesContext(context: $this->context, target: $this->target, at: $this->at);
    }
}
