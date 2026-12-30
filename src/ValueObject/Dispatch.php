<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use DateTimeImmutable;

/**
 * The permission to run one effect once, until a deadline. Only the claim of a
 * store gives it.
 *
 * @internal
 */
final readonly class Dispatch
{
    public function __construct(
        public InvocationCheckpoint $running,
        public DateTimeImmutable $deadline,
    ) {}
}
