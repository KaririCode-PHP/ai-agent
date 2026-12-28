<?php

declare(strict_types=1);

use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Integration\Database\DatabaseLease;
use KaririCode\AI\Agent\Integration\Database\DatabaseOutboxClaim;
use KaririCode\AI\Agent\Integration\Database\DatabaseReceipts;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Persistence\CheckpointRecord;
use KaririCode\AI\Agent\Persistence\OutboxRecord;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Persistence\ReconciliationAuthority;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use KaririCode\AI\Agent\Persistence\VerifiedResolution;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\CheckpointFixture;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\CheckpointProcessRace;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofConnection;
use KaririCode\AI\Agent\Tests\Support\Checkpoint\ProofOutcome;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$db = match ($argv[1] ?? '') {
    'sqlite' => ProofConnection::sqlite(),
    'pgsql' => ProofConnection::postgres(),
    'mariadb' => ProofConnection::mariaDb(),
    default => throw new LogicException('Use sqlite or a disposable pgsql or mariadb instance.'),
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
    $authority = new class implements ReconciliationAuthority {
        #[\Override]
        public function lookup(CheckpointRecord $unknown): ?VerifiedResolution
        {
            $proof = ReconciliationRecord::resolve(InvocationObservation::ReconciledSuccess, 'synthetic-42');

            return $proof === null ? null : new VerifiedResolution($unknown, $proof);
        }
    };
    $store = static fn(): DatabaseCheckpoints => new DatabaseCheckpoints(writer: $db->open(), original: static fn(): InvocationCheckpoint => $initial, authority: $authority);
    $authorized = $fixture->transition($initial, InvocationObservation::AuthorizationVerified);
    $running = $fixture->transition($authorized, InvocationObservation::DispatchIntentCommitted);
    $intent = new OutboxRecord(tenantId: 'tenant-a', invocationId: 'inv-1', attemptId: 'attempt-inv-1', requestHash: $initial->binding->requestHash, dispatchRevision: 2, status: 'pending');
    $unknown = $fixture->transition($running, InvocationObservation::OutcomeUncertain);
    $race = new CheckpointProcessRace();
    $leased = $fixture->record('lease-1', 'lease-key');
    $owner = DatabaseLease::forWorker(worker: 'first', seconds: 10, clock: static fn(): int => 100);
    $managed = new DatabaseCheckpoints(writer: $db->open(), original: static fn(): InvocationCheckpoint => $leased, lease: $owner);
    if ($owner === null || $managed->register($leased, 1) !== PersistenceOutcome::Inserted) {
        throw new LogicException('Lease setup failed.');
    }
    unset($managed);
    $results = $race->run(100, static function (int $index) use ($db, $leased): ProofOutcome {
        $worker = DatabaseLease::forWorker(worker: 'worker-' . $index, seconds: 10, clock: static fn(): int => 110);

        return match ($worker?->takeOver($db->open(), new CheckpointRecord($leased, 1))) {
            PersistenceOutcome::Saved => ProofOutcome::Saved,
            PersistenceOutcome::Conflict => ProofOutcome::Conflict,
            default => ProofOutcome::Unconfirmed,
        };
    });
    $counts = array_count_values($results);
    $managed = new DatabaseCheckpoints(writer: $db->open(), original: static fn(): InvocationCheckpoint => $leased, lease: $owner);
    if (($counts['Saved'] ?? 0) !== 1 || ($counts['Conflict'] ?? 0) !== 99
        || $managed->load('tenant-a', 'lease-1')?->fenceToken !== 2) {
        throw new LogicException('Unexpected lease takeover outcome.');
    }
    unset($managed);
    echo "PASS lease takeover 1 winner, 99 Conflict\n";
    $operations = [
        'register' => static fn(): PersistenceOutcome => $store()->register($initial, 1),
        'authorize' => static fn(): PersistenceOutcome => $store()->commitTransition(new CheckpointRecord($authorized, 2), $initial->revision),
        'outbox' => static fn(): PersistenceOutcome => $store()->commitTransition(next: new CheckpointRecord($running, 3), expectedRevision: $authorized->revision, outbox: $intent),
        'inbox' => static fn(): PersistenceOutcome => (new DatabaseReceipts($db->open()))->record('tenant-a', 'm', $initial->binding->requestHash),
        'claim' => static fn(): PersistenceOutcome => (new DatabaseOutboxClaim($db->open(), new CheckpointRecord($running, 3)))->claim($running->binding, $running->identity->attemptId) ? PersistenceOutcome::Inserted : PersistenceOutcome::Replayed,
        'uncertain' => static fn(): PersistenceOutcome => $store()->commitTransition(new CheckpointRecord($unknown, 4), $running->revision),
        'resolve' => static fn(): PersistenceOutcome => $store()->reconcile(tenantId: 'tenant-a', invocationId: 'inv-1', fence: 5),
    ];
    foreach ($operations as $name => $work) {
        $results = $race->run(100, static fn(): ProofOutcome => match ($work()) {
            PersistenceOutcome::Inserted, PersistenceOutcome::Saved => ProofOutcome::Saved,
            PersistenceOutcome::Replayed => ProofOutcome::Replayed,
            PersistenceOutcome::Conflict => ProofOutcome::Conflict,
            default => ProofOutcome::Unconfirmed,
        });
        $counts = array_count_values($results);
        $loser = \in_array($name, ['authorize', 'outbox', 'uncertain', 'resolve'], true) ? 'Conflict' : 'Replayed';
        if (($counts['Saved'] ?? 0) !== 1 || ($counts[$loser] ?? 0) !== 99) {
            throw new LogicException('Unexpected race outcomes for ' . $name);
        }
        echo 'PASS ' . $name . ' 1 winner, 99 ' . $loser . "\n";
    }

    if ($store()->load('tenant-a', 'inv-1')?->fenceToken !== 5
        || $db->open()->executeQuery('SELECT status FROM kc_ai_agent_outbox')->fetchFirstColumn() !== ['closed']
        || $db->open()->executeQuery('SELECT resolved_phase FROM kc_ai_agent_resolution')->fetchFirstColumn() !== ['succeeded']) {
        throw new LogicException('Unexpected durable dispatch state.');
    }
} finally {
    $db->remove();
}
