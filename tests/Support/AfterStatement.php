<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use Closure;
use KaririCode\Database\Event\QueryExecuted;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Does something as soon as a connection ran a number of statements, also inside a transaction. */
final class AfterStatement implements EventDispatcherInterface
{
    /** @param Closure(): mixed $do */
    public function __construct(private int $statement, private readonly Closure $do) {}

    #[\Override]
    public function dispatch(object $event): object
    {
        if ($event instanceof QueryExecuted && --$this->statement === 0) {
            ($this->do)();
        }

        return $event;
    }
}
