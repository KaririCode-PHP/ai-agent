<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use KaririCode\AI\Agent\Lifecycle\InvocationObservation;

/**
 * Real process races and process-death observations against one disposable
 * DBAL-backed database. No policy or external effects are exercised.
 */
final readonly class PersistentCheckpointProof
{
    public function __construct(private ProofConnection $database) {}

    public function run(): void
    {
        $this->database->provision();
        foreach ([4, 16] as $workers) {
            $this->raceRegistration($workers, false);
            $this->raceRegistration($workers, true);
            $this->raceCas($workers);
        }

        $this->killAfterCommit();
        $this->killBeforeCommit();
    }

    private function raceRegistration(int $workers, bool $different): void
    {
        $fixture = new CheckpointFixture(tenant: 'tenant-insert-' . $workers . ($different ? '-conflict' : '-same'));
        $results = (new CheckpointProcessRace())->run($workers, function (int $index) use ($fixture, $different): ProofOutcome {
            $record = $fixture->record(invocation: 'inv-' . $index, digest: $different ? hash('sha256', 'arguments-' . $index) : '');

            return (new DatabaseCheckpointProofStore($this->database->open(), $fixture->context))->register($record, $fixture->at);
        });

        $this->verifyRace($results, ProofOutcome::Inserted, $different ? ProofOutcome::Conflict : ProofOutcome::Replayed);
        $tenant = $fixture->record()->binding->tenantId;
        self::require($this->database->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_checkpoint_proof WHERE tenant_id = ?', [$tenant])->fetchOne() === 1);
        echo 'PASS ' . $tenant . ' one inserted row and exact competing outcomes' . PHP_EOL;
    }

    private function raceCas(int $workers): void
    {
        $fixture = new CheckpointFixture(tenant: 'tenant-cas-' . $workers);
        $record = $fixture->record();
        self::require((new DatabaseCheckpointProofStore($this->database->open(), $fixture->context))->register($record, $fixture->at) === ProofOutcome::Inserted);
        $results = (new CheckpointProcessRace())->run($workers, function (int $index) use ($fixture, $record): ProofOutcome {
            $fact = $index % 2 === 0 ? InvocationObservation::AuthorizationVerified : InvocationObservation::AuthorizationOrApprovalDenied;

            return (new DatabaseCheckpointProofStore($this->database->open(), $fixture->context))->compareAndSwap(
                checkpoint: $record,
                expected: $record->revision,
                observation: $fact,
                at: $fixture->at,
            );
        });

        $this->verifyRace($results, ProofOutcome::Saved, ProofOutcome::Conflict);
        $row = $this->database->open()->executeQuery('SELECT state, revision FROM kc_ai_checkpoint_proof WHERE tenant_id = ?', [$record->binding->tenantId])->fetchNumeric();
        self::require($row === ['authorized', 1] || $row === ['denied', 1]);
        echo 'PASS ' . $record->binding->tenantId . ' one saved revision and stale competitors' . PHP_EOL;
    }

    private function killAfterCommit(): void
    {
        $fixture = new CheckpointFixture(tenant: 'tenant-after-commit');
        $record = $fixture->record();
        $this->killWorker(function () use ($fixture, $record): void {
            self::require((new DatabaseCheckpointProofStore($this->database->open(), $fixture->context))->register($record, $fixture->at) === ProofOutcome::Inserted);
        });

        self::require((new DatabaseCheckpointProofStore($this->database->open(), $fixture->context))->register($record, $fixture->at) === ProofOutcome::Replayed);
        self::require($this->database->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_checkpoint_proof WHERE tenant_id = ?', [$record->binding->tenantId])->fetchOne() === 1);
        echo 'PASS process killed after commit; restart observes replay only' . PHP_EOL;
    }

    private function killBeforeCommit(): void
    {
        $fixture = new CheckpointFixture(tenant: 'tenant-before-commit');
        $record = $fixture->record();
        self::require((new DatabaseCheckpointProofStore($this->database->open(), $fixture->context))->register($record, $fixture->at) === ProofOutcome::Inserted);

        $this->killWorker(function () use ($record): void {
            $writer = $this->database->open();
            $writer->beginTransaction();
            self::require($writer->executeStatement('UPDATE kc_ai_checkpoint_proof SET state = ? WHERE tenant_id = ? AND invocation_id = ?', ['denied', $record->binding->tenantId, $record->identity->invocationId]) === 1);
            // Deliberately terminate while the real DBAL transaction is open.
            self::require(posix_kill(posix_getpid(), SIGKILL));
        });

        $row = $this->database->open()->executeQuery('SELECT state, revision FROM kc_ai_checkpoint_proof WHERE tenant_id = ?', [$record->binding->tenantId])->fetchNumeric();
        self::require($row === ['proposed', 0]);
        echo 'PASS process killed before commit; uncommitted change absent after restart' . PHP_EOL;
    }

    /** @param list<string> $results */
    private function verifyRace(array $results, ProofOutcome $winner, ProofOutcome $loser): void
    {
        $counts = array_count_values($results);
        self::require($counts === [$winner->name => 1, $loser->name => \count($results) - 1]
            || $counts === [$loser->name => \count($results) - 1, $winner->name => 1]);
    }

    private function killWorker(\Closure $work): void
    {
        $pid = pcntl_fork();
        self::require($pid >= 0);
        if ($pid === 0) {
            $work();
            self::require(posix_kill(posix_getpid(), SIGKILL));
            exit(1);
        }

        $status = CheckpointProcessWait::status($pid);
        self::require(pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL);
    }

    private static function require(bool $condition): void
    {
        if (!$condition) {
            throw new \LogicException('Checkpoint durability proof failed.');
        }
    }
}
