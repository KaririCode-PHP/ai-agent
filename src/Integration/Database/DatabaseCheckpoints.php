<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Integration\Database;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Contract\CheckpointStore;
use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Enum\PersistenceOutcome;
use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\Exception\OpenTransactionException;
use KaririCode\AI\Agent\ValueObject\Dispatch;
use KaririCode\AI\Agent\ValueObject\InvocationCheckpoint;
use KaririCode\AI\Agent\ValueObject\InvocationLimits;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Exception\QueryException;

/**
 * Keeps one row for each invocation in SQLite, PostgreSQL, MySQL or MariaDB.
 *
 * Every change of a worker is one UPDATE that names the revision and the fence
 * that it saw, so of several workers one wins. The lease only says when another
 * worker may take over; it is never what makes a write safe. Evidence locks the
 * row instead, because it counts whoever brings it.
 *
 * An application builds the store and hands it to an InvocationExecutor. The
 * methods are internal.
 *
 * Preconditions: the tables of resources/database/agent.sql exist. The
 * connection goes to the primary server, because a replica can answer with an
 * older state. No transaction of the application is open on it, and autocommit
 * is on. The clocks of all workers agree: one that is ahead by more than the
 * lease minus the time of the effect takes over an invocation whose effect
 * still runs.
 *
 * Thread-safety: several workers use the same tables at the same time. One
 * object belongs to one process, like its connection.
 *
 * Side effects: reads and writes the two tables. Deletes nothing.
 *
 * Example:
 *
 * ```php
 * use Composer\InstalledVersions;
 * use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
 * use KaririCode\AI\Agent\ValueObject\InvocationLimits;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 *
 * // once, for example in a migration
 * $tables = InstalledVersions::getInstallPath('kariricode/ai-agent') . '/resources/database/agent.sql';
 * $connection->executeStatement((string) file_get_contents($tables));
 *
 * $store = new DatabaseCheckpoints(
 *     writer: $connection,
 *     limits: new InvocationLimits(effectSeconds: 10, leaseSeconds: 30),
 *     now: static fn () => new DateTimeImmutable(),
 * );
 * assert($store instanceof DatabaseCheckpoints);   // goes into the InvocationExecutor
 * ```
 *
 * References: KC-AI-011-R01, R03, R05, R07; ADR-002.
 *
 * @experimental
 */
final readonly class DatabaseCheckpoints implements CheckpointStore
{
    /** How often recovery looks again after a faster worker took what it saw. A replica that lags would show the same row for ever. */
    private const int TRIES = 100;

    /** The name of this worker. It is random, so that two workers never share one. */
    private string $owner;

    private StoredEvidence $evidence;

    /**
     * @param Connection $writer a session on the primary server
     * @param Closure(): DateTimeImmutable $now
     */
    public function __construct(
        private Connection $writer,
        private InvocationLimits $limits,
        private Closure $now,
    ) {
        $this->owner = bin2hex(random_bytes(16));
        $this->evidence = new StoredEvidence($writer);
    }

    #[\Override]
    public function register(InvocationCheckpoint $proposed): PersistenceOutcome
    {
        $this->refuseOpenTransaction();
        $at = ($this->now)();
        $row = [
            ...StoredCheckpoint::keys($proposed),
            ...StoredCheckpoint::proposal($proposed),
            'phase' => InvocationState::Proposed->value,
            'revision' => $proposed->revision,
            'fence' => $proposed->fence,
            'lease_owner' => $this->owner,
            'lease_until' => $this->leaseFrom($at, $proposed->fence),
            'proposed_at' => StoredCheckpoint::micros($at),
        ];
        try {
            $this->writer->insert(table: 'kc_ai_agent_checkpoint', data: $row, types: self::types(array_values($row)));

            return PersistenceOutcome::Inserted;
        } catch (QueryException $failure) {
            return $this->taken($proposed) ?? throw $failure;
        }
    }

    /** Why the database refused a new row, whose keys are unique in the tenant; null when it was something else. */
    private function taken(InvocationCheckpoint $proposed): ?PersistenceOutcome
    {
        if ($this->holder($proposed) !== null) {
            return PersistenceOutcome::Replayed;
        }

        foreach (['replay_key', 'invocation_key', 'attempt_key'] as $column) {
            if ($this->find($proposed, $column) !== null) {
                return PersistenceOutcome::Conflict;
            }
        }

        return null;
    }

    #[\Override]
    public function holder(InvocationCheckpoint $proposed): ?InvocationCheckpoint
    {
        $holder = $this->find($proposed, 'replay_key');

        return $holder !== null && $holder->binding->sameRequest($proposed->binding) ? $holder : null;
    }

    #[\Override]
    public function load(string $tenantId, string $invocationId): ?InvocationCheckpoint
    {
        return $this->read(tenant: hash('sha256', $tenantId), column: 'invocation_key', key: hash('sha256', $invocationId));
    }

    /**
     * The stored invocation that shares a key with this one.
     *
     * @param 'attempt_key'|'invocation_key'|'replay_key' $column
     */
    private function find(InvocationCheckpoint $invocation, string $column): ?InvocationCheckpoint
    {
        $keys = StoredCheckpoint::keys($invocation);

        return $this->read(tenant: $keys['tenant_key'], column: $column, key: $keys[$column]);
    }

    /** @param 'attempt_key'|'invocation_key'|'replay_key' $column */
    private function read(string $tenant, string $column, string $key): ?InvocationCheckpoint
    {
        $row = $this->writer->executeQuery("SELECT * FROM kc_ai_agent_checkpoint WHERE tenant_key = ? AND {$column} = ?", [$tenant, $key])->fetchAssociative();

        return $row === false ? null : StoredCheckpoint::restore($row);
    }

    #[\Override]
    public function commit(InvocationCheckpoint $held, InvocationState $next, ?string $reference = null): ?InvocationCheckpoint
    {
        $isStep = $next !== InvocationState::Running && $held->state !== InvocationState::Unknown;
        $changed = $isStep ? $held->after($next, $reference) : null;

        return $changed !== null && $this->replace(from: $held, to: $changed, at: ($this->now)()) ? $changed : null;
    }

    #[\Override]
    public function claim(InvocationCheckpoint $authorized): ?Dispatch
    {
        $running = $authorized->after(InvocationState::Running);
        // Read the clock before the write: the lease and the deadline then start together, also when the write is slow.
        $at = ($this->now)();

        return $running !== null && $this->replace(from: $authorized, to: $running, at: $at)
            // An interval counts seconds. modify() would add an hour when the clocks of the time zone go back meanwhile.
            ? new Dispatch(running: $running, deadline: $at->add(new \DateInterval("PT{$this->limits->effectSeconds}S")))
            : null;
    }

    #[\Override]
    public function takeOver(): ?InvocationCheckpoint
    {
        $this->refuseOpenTransaction();
        $at = ($this->now)();
        $left = $this->waiting($at);
        for ($try = 1; $left !== null && $try <= self::TRIES; ++$try) {
            $taken = $left->takenOver();
            if ($taken === null || $this->replace(from: $left, to: $taken, at: $at)) {
                return $taken;
            }
            // Another worker was faster. The invocation does not wait any more, and the next one comes.
            $left = $this->waiting($at);
        }

        return null;
    }

    /** The invocation whose lease ended first, unless recovery has asked for evidence as often as it may. */
    private function waiting(DateTimeImmutable $at): ?InvocationCheckpoint
    {
        $conditions = [StoredCheckpoint::micros($at), $this->limits->reconciliations];
        $row = $this->writer->executeQuery(
            sql: 'SELECT * FROM kc_ai_agent_checkpoint WHERE lease_until <= ? AND fence <= ? ORDER BY lease_until LIMIT 1',
            params: $conditions,
            types: self::types($conditions),
        )->fetchAssociative();

        try {
            return $row === false ? null : StoredCheckpoint::restore($row);
        } catch (CorruptRecordException $damaged) {
            // It would come first every time, and nobody would get to the others.
            $this->execute(
                'UPDATE kc_ai_agent_checkpoint SET lease_until = ? WHERE tenant_key = ? AND invocation_key = ?',
                [StoredCheckpoint::micros($at->modify('+1 day')), $damaged->tenantKey, $damaged->invocationKey],
            );

            throw $damaged;
        }
    }

    #[\Override]
    public function reconcile(InvocationCheckpoint $unknown, ReconciliationRecord $evidence): PersistenceOutcome
    {
        $this->refuseOpenTransaction();
        $outcome = PersistenceOutcome::Conflict;
        try {
            $this->writer->transactional(function () use ($unknown, $evidence, &$outcome): void {
                $outcome = $this->settle($unknown, $evidence);
            });
        } catch (QueryException $failure) {
            // A reference is unique in the tenant, and another worker can have used this one at the same moment.
            return $this->evidence->belongsToAnother($unknown, $evidence) ? PersistenceOutcome::Denied : throw $failure;
        }

        return $outcome;
    }

    /** Runs in a transaction, so that an end is never stored without its evidence. */
    private function settle(InvocationCheckpoint $unknown, ReconciliationRecord $evidence): PersistenceOutcome
    {
        $keys = StoredCheckpoint::keys($unknown);
        $row = ['tenant_key' => $keys['tenant_key'], 'invocation_key' => $keys['invocation_key']];
        // Changes nothing and locks the row, so that whoever comes second sees what the first one wrote.
        $this->execute('UPDATE kc_ai_agent_checkpoint SET revision = revision WHERE tenant_key = ? AND invocation_key = ?', array_values($row));
        $stored = $this->find($unknown, 'invocation_key');
        if ($stored === null || StoredCheckpoint::keys($stored) !== $keys) {
            return PersistenceOutcome::Conflict;
        }

        if ($stored->state !== InvocationState::Unknown && !$stored->state->isTerminal()) {
            return PersistenceOutcome::Conflict;
        }

        $at = ($this->now)();
        if (!$this->evidence->keep(invocation: $stored, evidence: $evidence, at: $at)) {
            return PersistenceOutcome::Denied;
        }
        $ended = $stored->after($evidence->happened ? InvocationState::Succeeded : InvocationState::Failed, $evidence->reference);
        if ($ended === null) {
            return $evidence->happened === ($stored->state === InvocationState::Succeeded) ? PersistenceOutcome::Replayed : PersistenceOutcome::Conflict;
        }

        $changes = $this->changes(from: $stored, to: $ended, at: $at);
        $this->writer->update(table: 'kc_ai_agent_checkpoint', data: $changes, criteria: $row, types: self::types(array_values($changes)));

        return PersistenceOutcome::Saved;
    }

    /**
     * Writes the change when the row is still the one that the worker saw. The
     * worker that holds the invocation keeps the fence; one that takes it over
     * raises it, and has to wait for the end of the lease.
     */
    private function replace(InvocationCheckpoint $from, InvocationCheckpoint $to, DateTimeImmutable $at): bool
    {
        // Before every change, because with autocommit off the statement before this one has begun a transaction.
        $this->refuseOpenTransaction();
        $keys = StoredCheckpoint::keys($from);
        $holds = $from->fence === $to->fence;
        $changes = $this->changes(from: $from, to: $to, at: $at);
        $written = $this->execute(
            'UPDATE kc_ai_agent_checkpoint SET ' . implode(' = ?, ', array_keys($changes)) . ' = ?
                WHERE tenant_key = ? AND invocation_key = ? AND binding_hash = ? AND phase = ? AND revision = ? AND fence = ?
                AND ' . ($holds ? 'lease_owner = ?' : 'lease_until <= ?'),
            [
                ...array_values($changes),
                $keys['tenant_key'], $keys['invocation_key'], $keys['binding_hash'], $from->state->value, $from->revision, $from->fence,
                $holds ? $this->owner : StoredCheckpoint::micros($at),
            ],
        );

        return $written === 1;
    }

    /** @return array<string, int|string|null> the columns that a change writes; the time of a state only when it is a new one */
    private function changes(InvocationCheckpoint $from, InvocationCheckpoint $to, DateTimeImmutable $at): array
    {
        $ends = $to->state->isTerminal();
        $reached = ($ends ? 'ended' : $to->state->value) . '_at';

        return [
            'phase' => $to->state->value,
            'revision' => $to->revision,
            'fence' => $to->fence,
            'reference' => $to->reference,
            'reference_key' => $to->reference === null ? null : hash('sha256', $to->reference),
            'lease_owner' => $this->owner,
            'lease_until' => $ends ? null : $this->leaseFrom($at, $to->fence),
            ...($from->state === $to->state ? [] : [$reached => StoredCheckpoint::micros($at)]),
        ];
    }

    /**
     * The connection counts only what was begun through it. The session knows the rest: a BEGIN that ran as a statement,
     * a transaction of the PDO handle, and MySQL with autocommit off, where a statement begins one by itself. PDO says
     * the same of a PostgreSQL session that was lost. That one answers no ping, and the next statement tells the reason.
     */
    private function refuseOpenTransaction(): void
    {
        $session = $this->writer->nativeConnection();
        if ($this->writer->isTransactionActive() || ($session instanceof \PDO && $session->inTransaction() && $this->writer->ping())) {
            throw OpenTransactionException::beforeAWrite();
        }
    }

    /** @param list<int|string|null> $params */
    private function execute(string $sql, array $params): int
    {
        return $this->writer->executeStatement(sql: $sql, params: $params, types: self::types($params));
    }

    /**
     * @param list<int|string|null> $params
     *
     * @return list<int>
     */
    private static function types(array $params): array
    {
        return array_map(
            static fn(int|string|null $value): int => (\is_int($value) ? ParameterType::INTEGER : ParameterType::STRING)->value,
            $params,
        );
    }

    private function leaseFrom(DateTimeImmutable $at, int $fence): int
    {
        return StoredCheckpoint::micros($at) + 1_000_000 * $this->limits->leaseSecondsOf($fence);
    }
}
