<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;

/** Request-local test double of the actual published Contract, never authentication. */
final class SyntheticContext implements ContextStorage
{
    /** @var array<class-string, object> */
    private array $values = [];

    public function __construct(Identity $identity)
    {
        $this->store(Identity::class, $identity);
    }

    #[\Override]
    public function store(string $type, object $value): void
    {
        if (!$value instanceof $type) {
            throw new \LogicException('Invalid synthetic context fixture.');
        }

        $this->values[$type] = $value;
    }

    #[\Override]
    public function find(string $type): ?object
    {
        $value = $this->values[$type] ?? null;

        return $value instanceof $type ? $value : null;
    }

    #[\Override]
    public function clear(): void
    {
        $this->values = [];
    }
}
