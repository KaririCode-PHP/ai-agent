<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;

/** The context of a request, with an identity that nobody authenticated. */
final class SyntheticContext implements ContextStorage
{
    /** @var array<class-string, object> */
    private array $values = [];

    public function __construct(?Identity $identity = null)
    {
        if ($identity !== null) {
            $this->store(Identity::class, $identity);
        }
    }

    #[\Override]
    public function store(string $type, object $value): void
    {
        if (!$value instanceof $type) {
            throw new \LogicException('The value is not of the type under which it is stored.');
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
