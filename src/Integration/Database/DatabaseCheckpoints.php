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
use KaririCode\Serializer\Core\CanonicalJson;

/**
 * Keeps one row for each invocation in the tables of resources/database/agent.sql.
 *
 * Every change is one UPDATE that names the revision and the fence that the
 * worker saw, so of several workers one wins. The lease only says when another
 * worker may take over; it is never what makes a write safe.
 *
 * @internal
 */
final readonly class DatabaseCheckpoints implements CheckpointStore
{
    /** The name of this worker. It is random, so that two workers never share one. */
    private string $owner;

    /**
     * @param Closure(string, string): ?InvocationCheckpoint $original the proposal of a tenant and an invocation id
     * @param Closure(): DateTimeImmutable $now
     */
    public function __construct(
        private Connection $writer,
        private Closure $original,
        private InvocationLimits $limits,
        private Closure $now,
    ) {
        $this->owner = bin2hex(random_bytes(16));
    }

    #[\Override]
    public function register(InvocationCheckpoint $proposed): PersistenceOutcome
    {
        $this->refuseOpenTransaction();
        try {
            $this->execute(
                "INSERT INTO kc_ai_agent_checkpoint (tenant_key, invocation_key, replay_key, binding_hash, phase, revision, fence, lease_owner, lease_until)
                    VALUES (?, ?, ?, ?, 'proposed', 0, 1, ?, ?)",
                [...self::keys($proposed), self::digest($proposed), $this->owner, $this->leaseFrom(($this->now)())],
            );

            return PersistenceOutcome::Inserted;
        } catch (QueryException $failure) {
            return $this->compare($proposed) ?? throw $failure;
        }
    }

    /** What the store already holds for the invocation or for its key; null when it holds neither. */
    private function compare(InvocationCheckpoint $proposed): ?PersistenceOutcome
    {
        $row = $this->writer->executeQuery(
            'SELECT binding_hash FROM kc_ai_agent_checkpoint WHERE tenant_key = ? AND (invocation_key = ? OR replay_key = ?)',
            self::keys($proposed),
        )->fetchNumeric();

        return match ($row) {
            false => null,
            [self::digest($proposed)] => PersistenceOutcome::Replayed,
            default => PersistenceOutcome::Conflict,
        };
    }

    #[\Override]
    public function load(string $tenantId, string $invocationId): ?InvocationCheckpoint
    {
        $row = $this->writer->executeQuery(
            'SELECT binding_hash, phase, revision, fence FROM kc_ai_agent_checkpoint WHERE tenant_key = ? AND invocation_key = ?',
            [hash('sha256', $tenantId), hash('sha256', $invocationId)],
        )->fetchAssociative();
        if ($row === false) {
            return null;
        }

        $original = ($this->original)($tenantId, $invocationId);
        if ($original === null || ($row['binding_hash'] ?? null) !== self::digest($original)) {
            throw QueryException::introspectionFailed();
        }

        return $original->stored(
            state: self::state($row['phase'] ?? null),
            revision: self::number($row['revision'] ?? null),
            fence: self::number($row['fence'] ?? null),
        );
    }

    #[\Override]
    public function commit(InvocationCheckpoint $held, InvocationObservation $fact): ?InvocationCheckpoint
    {
        $this->refuseOpenTransaction();
        $isStep = $fact !== InvocationObservation::DispatchClaimed && $held->state !== InvocationState::Unknown;
        $next = $isStep ? $held->after($fact) : null;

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
        $ended = $unknown->after($evidence->observation);

        return $ended !== null && true === $this->writer->transactional(fn(): bool => $this->settle(from: $unknown, to: $ended, evidence: $evidence))
            ? PersistenceOutcome::Saved
            : PersistenceOutcome::Conflict;
    }

    /**
     * Writes the change when the row is still the one that the worker saw. The
     * worker that holds the invocation keeps the fence; one that takes it over
     * raises it, and has to wait for the end of the lease.
     */
    private function replace(InvocationCheckpoint $from, InvocationCheckpoint $to, DateTimeImmutable $at): bool
    {
        [$tenant, $invocation] = self::keys($from);
        $holds = $from->fence === $to->fence;
        $written = $this->execute(
            'UPDATE kc_ai_agent_checkpoint SET phase = ?, revision = ?, fence = ?, lease_owner = ?, lease_until = ?
                WHERE tenant_key = ? AND invocation_key = ? AND binding_hash = ? AND phase = ? AND revision = ? AND fence = ?
                AND ' . ($holds ? 'lease_owner = ?' : 'lease_until <= ?'),
            [
                $to->state->value, $to->revision, $to->fence, $this->owner, $to->state->isTerminal() ? null : $this->leaseFrom($at),
                $tenant, $invocation, self::digest($from), $from->state->value, $from->revision, $from->fence,
                $holds ? $this->owner : self::micros($at),
            ],
        );

        return $written === 1;
    }

    /** Runs in a transaction: the end and its evidence are written together. */
    private function settle(InvocationCheckpoint $from, InvocationCheckpoint $to, ReconciliationRecord $evidence): bool
    {
        [$tenant, $invocation] = self::keys($from);
        $written = $this->execute(
            'UPDATE kc_ai_agent_checkpoint SET phase = ?, revision = ?, lease_until = NULL
                WHERE tenant_key = ? AND invocation_key = ? AND binding_hash = ? AND phase = ? AND revision = ?',
            [$to->state->value, $to->revision, $tenant, $invocation, self::digest($from), $from->state->value, $from->revision],
        );
        if ($written === 1) {
            $this->execute(
                'INSERT INTO kc_ai_agent_resolution (tenant_key, invocation_key, evidence_ref, evidence_key, resolved_phase) VALUES (?, ?, ?, ?, ?)',
                [$tenant, $invocation, $evidence->evidence, hash('sha256', $evidence->evidence), $to->state->value],
            );
        }

        return $written === 1;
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
        return $this->writer->executeStatement(sql: $sql, params: $params, types: array_map(
            static fn(int|string|null $value): int => (\is_int($value) ? ParameterType::INTEGER : ParameterType::STRING)->value,
            $params,
        ));
    }

    private function leaseFrom(DateTimeImmutable $at): int
    {
        return self::micros($at->modify("+{$this->limits->leaseSeconds} seconds"));
    }

    private static function micros(DateTimeImmutable $at): int
    {
        return (int) $at->format('Uu');
    }

    /** @return array{string, string, string} */
    private static function keys(InvocationCheckpoint $checkpoint): array
    {
        return [
            hash('sha256', $checkpoint->binding->tenantId),
            hash('sha256', $checkpoint->identity->invocationId),
            hash('sha256', $checkpoint->identity->idempotencyKey),
        ];
    }

    private static function digest(InvocationCheckpoint $checkpoint): string
    {
        return hash('sha256', CanonicalJson::of([
            ...self::keys($checkpoint),
            $checkpoint->identity->correlationId,
            $checkpoint->identity->attemptId,
            $checkpoint->binding->requestHash,
            $checkpoint->binding->expiresAt->format('U.u'),
        ]));
    }

    private static function state(mixed $value): InvocationState
    {
        return (\is_string($value) ? InvocationState::tryFrom($value) : null) ?? throw QueryException::introspectionFailed();
    }

    private static function number(mixed $value): int
    {
        if (\is_int($value) || (\is_string($value) && (string) (int) $value === $value)) {
            return (int) $value;
        }

        throw QueryException::introspectionFailed();
    }
}
