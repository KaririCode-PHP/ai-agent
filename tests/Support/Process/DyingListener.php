<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Process;

use KaririCode\Database\Event\QueryExecuted;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Kills its process as soon as its connection ran a number of statements, also inside a transaction. */
final class DyingListener implements EventDispatcherInterface
{
    public function __construct(private int $statements) {}

    #[\Override]
    public function dispatch(object $event): object
    {
        if ($event instanceof QueryExecuted && --$this->statements === 0) {
            Child::die();
        }

        return $event;
    }
}
