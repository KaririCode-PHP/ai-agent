<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Contract\AuthorizationPolicy;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;

/** A policy that answers what the test says, and counts how often it was asked. */
final class CallbackPolicy implements AuthorizationPolicy
{
    public int $calls = 0;

    /** @param Closure(): bool $decision */
    public function __construct(private readonly Closure $decision) {}

    #[\Override]
    public function allows(AuthorizationBinding $binding, DateTimeImmutable $at): bool
    {
        ++$this->calls;

        return ($this->decision)();
    }
}
