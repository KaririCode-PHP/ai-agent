<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use Closure;
use KaririCode\AI\Agent\Contract\ReconciliationAuthority;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;

/** An authority that answers what the test says, and keeps what it was asked. */
final class CallbackAuthority implements ReconciliationAuthority
{
    /** @var list<array{InvocationIdentity, AuthorizationBinding}> */
    public array $questions = [];

    /** @param Closure(InvocationIdentity): ?ReconciliationRecord $answer */
    public function __construct(private readonly Closure $answer) {}

    #[\Override]
    public function lookup(InvocationIdentity $identity, AuthorizationBinding $binding): ?ReconciliationRecord
    {
        $this->questions[] = [$identity, $binding];

        return ($this->answer)($identity);
    }
}
