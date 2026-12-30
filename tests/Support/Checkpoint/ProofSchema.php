<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use KaririCode\Database\Contract\Connection;

/** Disposable development fixture; no SQL migration mechanism. */
final class ProofSchema
{
    public static function install(Connection $connection): void
    {
        foreach (['checkpoint', 'outbox', 'inbox', 'effect'] as $table) {
            $ddl = file_get_contents(__DIR__ . '/../../fixtures/' . $table . '-proof.sql');
            if ($ddl === false) {
                throw new \LogicException('Missing checkpoint proof fixture.');
            }
            $connection->executeStatement($ddl);
        }
    }
}
