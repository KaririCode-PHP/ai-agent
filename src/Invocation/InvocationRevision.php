<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/** Nonnegative revision within the native exact PHP integer domain. @internal */
final readonly class InvocationRevision
{
    private function __construct(public int $value) {}

    public static function initial(): self
    {
        return new self(0);
    }

    public static function from(int $value): ?self
    {
        return $value >= 0 ? new self($value) : null;
    }

    public function next(): ?self
    {
        return $this->value < PHP_INT_MAX ? new self($this->value + 1) : null;
    }
}
