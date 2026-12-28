<?php

declare(strict_types=1);

use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Integration\Database\DatabaseReceipts;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Persistence\CheckpointRecord;
use KaririCode\AI\Agent\Persistence\OutboxRecord;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\CheckpointFixture;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\CheckpointProcessRace;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofConnection;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofOutcome;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$db = match ($argv[1] ?? '') {
    'sqlite' => ProofConnection::sqlite(),
    'pgsql' => ProofConnection::postgres(),
    default => throw new LogicException('Use sqlite or a disposable pgsql instance.'),
};

try {
    $schema = file_get_contents(__DIR__ . '/../../resources/database/agent.sql');
    if ($schema === false) {
        throw new LogicException('Missing agent schema.');
    }

    foreach (explode(';', $schema) as $statement) {
        if (trim($statement) !== '') {
            $db->open()->executeStatement($statement);
        }
    }

    $fixture = new CheckpointFixture();
    $initial = $fixture->record();
    $store = static fn(): DatabaseCheckpoints => new DatabaseCheckpoints($db->open(), static fn(): InvocationCheckpoint => $initial);
    $authorized = $fixture->transition($initial, InvocationObservation::AuthorizationVerified);
    $running = $fixture->transition($authorized, InvocationObservation::DispatchIntentCommitted);
    $intent = new OutboxRecord(tenantId: 'tenant-a', invocationId: 'inv-1', attemptId: 'attempt-inv-1', requestHash: $initial->binding->requestHash, dispatchRevision: 2, status: 'pending');
    $race = new CheckpointProcessRace();
    $operations = [
        'register' => static fn(): PersistenceOutcome => $store()->register($initial, 1),
        'authorize' => static fn(): PersistenceOutcome => $store()->commitTransition(new CheckpointRecord($authorized, 2), $initial->revision),
        'outbox' => static fn(): PersistenceOutcome => $store()->commitTransition(next: new CheckpointRecord($running, 3), expectedRevision: $authorized->revision, outbox: $intent),
        'inbox' => static fn(): PersistenceOutcome => (new DatabaseReceipts($db->open()))->record('tenant-a', 'm', $initial->binding->requestHash),
        'claim' => static fn(): PersistenceOutcome => (new DatabaseReceipts($db->open()))->claim($initial->binding, 'm') ? PersistenceOutcome::Inserted : PersistenceOutcome::Replayed,
    ];
    foreach ($operations as $name => $work) {
        $results = $race->run(100, static fn(): ProofOutcome => match ($work()) {
            PersistenceOutcome::Inserted, PersistenceOutcome::Saved => ProofOutcome::Saved,
            PersistenceOutcome::Replayed => ProofOutcome::Replayed,
            PersistenceOutcome::Conflict => ProofOutcome::Conflict,
            default => ProofOutcome::Unconfirmed,
        });
        $counts = array_count_values($results);
        $loser = \in_array($name, ['authorize', 'outbox'], true) ? 'Conflict' : 'Replayed';
        if (($counts['Saved'] ?? 0) !== 1 || ($counts[$loser] ?? 0) !== 99) {
            throw new LogicException('Unexpected race outcomes for ' . $name);
        }
        echo 'PASS ' . $name . ' 1 winner, 99 ' . $loser . "\n";
    }

    if ($store()->load('tenant-a', 'inv-1')?->fenceToken !== 3
        || $db->open()->executeQuery('SELECT status FROM kc_ai_agent_outbox')->fetchFirstColumn() !== ['pending']) {
        throw new LogicException('Unexpected durable dispatch state.');
    }
} finally {
    $db->remove();
}
