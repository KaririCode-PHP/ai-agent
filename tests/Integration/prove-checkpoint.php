<?php

declare(strict_types=1);

use KaririCode\AI\Agent\Tests\Support\Checkpoint\PersistentCheckpointProof;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\PersistentOutboxProof;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofConnection;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$database = match ($argv[1] ?? '') {
    'sqlite' => ProofConnection::sqlite(),
    'pgsql' => ProofConnection::postgres(),
    default => throw new LogicException('Choose sqlite or an isolated pgsql database.'),
};

try {
    (new PersistentCheckpointProof($database))->run();
    (new PersistentOutboxProof($database))->run();
} finally {
    $database->remove();
}
