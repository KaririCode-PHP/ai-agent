<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use Closure;
use KaririCode\AI\Agent\Contract\AuthorizationPolicy;
use KaririCode\AI\Agent\ValueObject\InvocationProposal;
use KaririCode\Contract\Security\Identity;

/** A policy that answers what the test says, and counts how often it was asked. */
final class CallbackPolicy implements AuthorizationPolicy
{
    public int $calls = 0;

    /** @param Closure(Identity, InvocationProposal): bool $decision */
    public function __construct(private readonly Closure $decision) {}

    #[\Override]
    public function allows(Identity $person, InvocationProposal $proposal): bool
    {
        ++$this->calls;

        return ($this->decision)($person, $proposal);
    }
}
