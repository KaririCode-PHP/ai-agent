<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Integration\Database;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Exception\OpenTransactionException;
use KaririCode\AI\Agent\Invocation\Dispatch;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\CheckpointStore;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use KaririCode\AI\Agent\ValueObject\InvocationLimits;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Exception\QueryException;

/**
 * Keeps one row for each invocation in the tables of resources/database/agent.sql.
 *
 * Every change of a worker is one UPDATE that names the revision and the fence
 * that it saw, so of several workers one wins. The lease only says when another
 * worker may take over; it is never what makes a write safe. Evidence locks the
 * row instead, because it counts whoever brings it.
 *
 * @internal
 */
final readonly class DatabaseCheckpoints implements CheckpointStore
{
    /** The name of this worker. It is random, so that two workers never share one. */
    private string $owner;

    private StoredEvidence $evidence;

    /**
     * @param Connection $writer a session on the primary server, because a replica can answer with an older state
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
            'revision' => 0,
            'fence' => 1,
            'lease_owner' => $this->owner,
            'lease_until' => $this->leaseFrom($at),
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
    public function commit(InvocationCheckpoint $held, InvocationObservation $fact, ?string $reference = null): ?InvocationCheckpoint
    {
        $this->refuseOpenTransaction();
        $isStep = $fact !== InvocationObservation::DispatchClaimed && $held->state !== InvocationState::Unknown;
        $next = $isStep ? $held->after($fact, $reference) : null;

        return $next !== null && $this->replace(from: $held, to: $next, at: ($this->now)()) ? $next : null;
    }

    #[\Override]
    public function claim(InvocationCheckpoint $authorized): ?Dispatch
    {
        $this->refuseOpenTransaction();
        $running = $authorized->after(InvocationObservation::DispatchClaimed);
        // Read the clock before the write: the lease and the deadline then start together, also when the write is slow.
        $at = ($this->now)();

        return $running !== null && $this->replace(from: $authorized, to: $running, at: $at)
            ? new Dispatch(running: $running, deadline: $at->modify("+{$this->limits->effectSeconds} seconds"))
            : null;
    }

    #[\Override]
    public function takeOver(InvocationCheckpoint $left): ?InvocationCheckpoint
    {
        $this->refuseOpenTransaction();
        $taken = $left->takenOver();

        return $taken !== null && $this->replace(from: $left, to: $taken, at: ($this->now)()) ? $taken : null;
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

        $ended = $stored->after($evidence->happened ? InvocationObservation::ReconciledSuccess : InvocationObservation::ReconciledAbsence, $evidence->reference);
        if ($ended === null && !$stored->state->isTerminal()) {
            return PersistenceOutcome::Conflict;
        }

        if ($this->evidence->belongsToAnother($stored, $evidence)) {
            return PersistenceOutcome::Denied;
        }

        $at = ($this->now)();
        $this->evidence->keep(invocation: $stored, evidence: $evidence, at: $at);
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
            'lease_until' => $ends ? null : $this->leaseFrom($at),
            ...($from->state === $to->state ? [] : [$reached => StoredCheckpoint::micros($at)]),
        ];
    }

    private function refuseOpenTransaction(): void
    {
        if ($this->writer->isTransactionActive()) {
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

    private function leaseFrom(DateTimeImmutable $at): int
    {
        return StoredCheckpoint::micros($at->modify("+{$this->limits->leaseSeconds} seconds"));
    }
}
