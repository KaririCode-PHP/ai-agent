<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Integration\Database;

use Closure;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Invocation\InvocationRevision;
use KaririCode\AI\Agent\Lifecycle\InvocationLifecycle;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\CheckpointRecord;
use KaririCode\AI\Agent\Persistence\CheckpointStore;
use KaririCode\AI\Agent\Persistence\OutboxRecord;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Persistence\ReconciliationAuthority;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Serializer\Core\CanonicalJson;

/** Dedicated writer. The host resolves the original immutable proposal by tenant and invocation. @internal */
final readonly class DatabaseCheckpoints implements CheckpointStore
{
    /** @param Closure(string, string): ?InvocationCheckpoint $original */
    public function __construct(private Connection $writer, private Closure $original, private ?ReconciliationAuthority $authority = null, private ?DatabaseLease $lease = null) {}

    #[\Override]
    public function register(InvocationCheckpoint $checkpoint, int $fenceToken): PersistenceOutcome
    {
        if ($checkpoint->state !== InvocationState::Proposed || $fenceToken < 1 || $this->writer->isTransactionActive()) {
            return PersistenceOutcome::Denied;
        }

        $keys = self::keys($checkpoint);
        $digest = self::digest($checkpoint);
        try {
            $count = $this->writer->executeStatement(
                sql: 'INSERT INTO kc_ai_agent_checkpoint (tenant_key, invocation_key, replay_key, binding_hash, phase, revision, fence, lease_owner, lease_until) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)',
                params: [...$keys, $digest, $checkpoint->state->value, $fenceToken, $this->lease?->owner, $this->lease?->deadline()],
                types: [5 => ParameterType::INTEGER->value],
            );

            return $count === 1 ? PersistenceOutcome::Inserted : PersistenceOutcome::Unconfirmed;
        } catch (\Throwable) {
            return $this->compare($keys, $digest);
        }
    }

    /** @param array{string,string,string} $keys */
    private function compare(array $keys, string $digest): PersistenceOutcome
    {
        try {
            [$tenant, $invocation, $replay] = $keys;
            $row = $this->writer->executeQuery(
                'SELECT binding_hash FROM kc_ai_agent_checkpoint WHERE tenant_key = ? AND (invocation_key = ? OR replay_key = ?)',
                [$tenant, $invocation, $replay],
            )->fetchNumeric();
            if ($row === false) {
                return PersistenceOutcome::Unconfirmed;
            }

            return $row === [$digest] ? PersistenceOutcome::Replayed : PersistenceOutcome::Conflict;
        } catch (\Throwable) {
            return PersistenceOutcome::Unconfirmed;
        }
    }

    /** @return array{string,string,string} */
    private static function keys(InvocationCheckpoint $checkpoint): array
    {
        return [
            hash('sha256', $checkpoint->binding->tenantId),
            hash('sha256', $checkpoint->identity->invocationId),
            hash('sha256', $checkpoint->identity->idempotencyKey),
        ];
    }

    public static function digest(InvocationCheckpoint $checkpoint): string
    {
        return hash('sha256', CanonicalJson::of([
            ...self::keys($checkpoint),
            $checkpoint->identity->correlationId,
            $checkpoint->identity->attemptId,
            $checkpoint->binding->requestHash,
            $checkpoint->binding->expiresAt->format('U.u'),
        ]));
    }

    #[\Override]
    public function load(string $tenantId, string $invocationId): ?CheckpointRecord
    {
        $row = $this->writer->executeQuery(
            'SELECT binding_hash, phase, revision, fence FROM kc_ai_agent_checkpoint WHERE tenant_key = ? AND invocation_key = ?',
            [hash('sha256', $tenantId), hash('sha256', $invocationId)],
        )->fetchAssociative();
        if ($row === false) {
            return null;
        }

        $original = ($this->original)($tenantId, $invocationId);
        if ($original === null || $original->binding->tenantId !== $tenantId || $original->identity->invocationId !== $invocationId
            || ($row['binding_hash'] ?? null) !== self::digest($original)) {
            throw QueryException::introspectionFailed();
        }

        return self::hydrate($original, $row);
    }

    /** @param array<string,mixed> $row */
    private static function hydrate(InvocationCheckpoint $original, array $row): CheckpointRecord
    {
        if (!isset($row['phase']) || !\is_string($row['phase'])) {
            throw QueryException::introspectionFailed();
        }

        $state = InvocationState::from($row['phase']);
        $revision = InvocationRevision::from(self::number($row['revision'] ?? null));
        $fence = self::number($row['fence'] ?? null);
        $restored = $revision === null ? null : $original->restore($state, $revision);
        if ($restored === null || $fence < 1) {
            throw QueryException::introspectionFailed();
        }

        return new CheckpointRecord($restored, $fence);
    }

    private static function number(mixed $value): int
    {
        if (\is_int($value) || (\is_string($value) && (string) (int) $value === $value)) {
            return (int) $value;
        }

        throw QueryException::introspectionFailed();
    }

    #[\Override]
    public function commitTransition(CheckpointRecord $next, InvocationRevision $expectedRevision, ?OutboxRecord $outbox = null): PersistenceOutcome
    {
        try {
            if ($this->writer->isTransactionActive() || !self::validIntent($next->checkpoint, $outbox)) {
                return PersistenceOutcome::Denied;
            }

            return $this->prepare(next: $next, expected: $expectedRevision, intent: $outbox);
        } catch (\Throwable) {
            return PersistenceOutcome::Unconfirmed;
        }
    }

    /** Resolve only the durable revision inspected by the independent authority. */
    public function reconcile(string $tenantId, string $invocationId, int $fence): PersistenceOutcome
    {
        try {
            if ($this->authority === null || $this->writer->isTransactionActive()) {
                return PersistenceOutcome::Denied;
            }

            $stored = $this->load($tenantId, $invocationId);
            if ($stored === null || $stored->checkpoint->state !== InvocationState::Unknown || $fence < $stored->fenceToken) {
                return PersistenceOutcome::Conflict;
            }

            $proof = $this->authority->lookup($stored);
            if ($proof === null || !self::matchesSubject($stored, $proof->subject)) {
                return PersistenceOutcome::Denied;
            }

            return $this->resolve(stored: $stored, proof: $proof->record, fence: $fence);
        } catch (\Throwable) {
            return PersistenceOutcome::Unconfirmed;
        }
    }

    private static function matchesSubject(CheckpointRecord $stored, CheckpointRecord $subject): bool
    {
        return $subject->checkpoint->state === InvocationState::Unknown
            && $subject->fenceToken === $stored->fenceToken
            && $subject->checkpoint->revision->value === $stored->checkpoint->revision->value
            && self::digest($subject->checkpoint) === self::digest($stored->checkpoint);
    }

    private function resolve(CheckpointRecord $stored, ReconciliationRecord $proof, int $fence): PersistenceOutcome
    {
        if ($this->writer->isTransactionActive()) {
            return PersistenceOutcome::Denied;
        }

        $expected = $stored->checkpoint->revision;
        $replacement = $stored->checkpoint->prepare(
            expectedRevision: $expected,
            observation: $proof->observation,
            lifecycle: new InvocationLifecycle(),
        )->replacement;
        if ($replacement === null) {
            return PersistenceOutcome::Denied;
        }

        $next = new CheckpointRecord($replacement, $fence);

        return self::confirmed($this->writer->transactional(
            function (Connection $writer) use ($next, $expected, $proof): PersistenceOutcome {
                if (!$this->swap(writer: $writer, next: $next, expected: $expected, phase: InvocationState::Unknown)) {
                    return PersistenceOutcome::Conflict;
                }

                self::retire(writer: $writer, next: $next, prior: 'unknown');
                self::audit(writer: $writer, next: $next, proof: $proof);

                return PersistenceOutcome::Saved;
            },
        ));
    }

    private static function audit(Connection $writer, CheckpointRecord $next, ReconciliationRecord $proof): void
    {
        $checkpoint = $next->checkpoint;
        [$tenant, $invocation] = self::keys($checkpoint);
        $count = $writer->executeStatement(
            sql: 'INSERT INTO kc_ai_agent_resolution (tenant_key, invocation_key, request_hash, attempt_id, evidence_ref, evidence_key, resolved_phase, revision, fence) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            params: [$tenant, $invocation, $checkpoint->binding->requestHash, $checkpoint->identity->attemptId, $proof->evidence, hash('sha256', $proof->evidence), $checkpoint->state->value, $checkpoint->revision->value, $next->fenceToken],
            types: [7 => ParameterType::INTEGER->value, 8 => ParameterType::INTEGER->value],
        );
        if ($count !== 1) {
            throw QueryException::executeFailed();
        }
    }

    private static function confirmed(mixed $result): PersistenceOutcome
    {
        return $result instanceof PersistenceOutcome ? $result : PersistenceOutcome::Unconfirmed;
    }

    private static function validIntent(InvocationCheckpoint $next, ?OutboxRecord $intent): bool
    {
        if ($next->state !== InvocationState::Running) {
            return $intent === null;
        }

        return $intent !== null && $intent->status === 'pending'
            && $intent->tenantId === $next->binding->tenantId
            && $intent->invocationId === $next->identity->invocationId
            && $intent->attemptId === $next->identity->attemptId
            && $intent->requestHash === $next->binding->requestHash
            && $intent->dispatchRevision === $next->revision->value;
    }

    private function prepare(CheckpointRecord $next, InvocationRevision $expected, ?OutboxRecord $intent): PersistenceOutcome
    {
        $checkpoint = $next->checkpoint;
        if ($expected->next()?->value !== $checkpoint->revision->value) {
            return PersistenceOutcome::Conflict;
        }

        [$tenant, $invocation] = self::keys($checkpoint);
        $old = $this->writer->executeQuery(
            'SELECT phase FROM kc_ai_agent_checkpoint WHERE tenant_key = ? AND invocation_key = ? AND binding_hash = ? AND revision = ? AND fence <= ?',
            [$tenant, $invocation, self::digest($checkpoint), $expected->value, $next->fenceToken],
        )->fetchNumeric();
        if ($old === false || !isset($old[0]) || !\is_string($old[0])) {
            return PersistenceOutcome::Conflict;
        }

        $phase = InvocationState::from($old[0]);
        if (!self::allowed($phase, $checkpoint->state)) {
            return PersistenceOutcome::Denied;
        }

        // Begin with the guarded write. Reading in a deferred SQLite transaction
        // can make concurrent readers fail on lock upgrade instead of losing CAS.
        return self::confirmed($this->writer->transactional(
            function (Connection $writer) use ($next, $expected, $phase, $intent): PersistenceOutcome {
                if (!$this->swap(writer: $writer, next: $next, expected: $expected, phase: $phase)) {
                    return PersistenceOutcome::Conflict;
                }

                if ($phase === InvocationState::Running) {
                    self::retire(writer: $writer, next: $next, prior: 'pending');
                }

                if ($intent !== null) {
                    self::enqueue(writer: $writer, next: $next, intent: $intent);
                }

                return PersistenceOutcome::Saved;
            },
        ));
    }

    private static function allowed(InvocationState $from, InvocationState $to): bool
    {
        if ($from === InvocationState::Unknown && $to !== InvocationState::Unknown) {
            return false;
        }

        $lifecycle = new InvocationLifecycle();
        foreach (InvocationObservation::cases() as $fact) {
            if ($lifecycle->next($from, $fact) === $to) {
                return true;
            }
        }

        return false;
    }

    private function swap(Connection $writer, CheckpointRecord $next, InvocationRevision $expected, InvocationState $phase): bool
    {
        $checkpoint = $next->checkpoint;
        [$tenant, $invocation] = self::keys($checkpoint);
        if (!DatabaseLease::permits(writer: $writer, record: $next, lease: $this->lease)) {
            return false;
        }

        $int = ParameterType::INTEGER->value;
        $count = $writer->executeStatement(
            sql: 'UPDATE kc_ai_agent_checkpoint SET phase = ?, revision = ?, fence = ? WHERE tenant_key = ? AND invocation_key = ? AND binding_hash = ? AND phase = ? AND revision = ? AND fence <= ?',
            params: [$checkpoint->state->value, $checkpoint->revision->value, $next->fenceToken, $tenant, $invocation, self::digest($checkpoint), $phase->value, $expected->value, $next->fenceToken],
            types: [1 => $int, 2 => $int, 7 => $int, 8 => $int],
        );

        return match ($count) {
            0 => false,
            1 => true,
            default => throw QueryException::executeFailed(),
        };
    }

    private static function retire(Connection $writer, CheckpointRecord $next, string $prior): void
    {
        $checkpoint = $next->checkpoint;
        [$tenant, $invocation] = self::keys($checkpoint);
        $status = $checkpoint->state === InvocationState::Unknown ? 'unknown' : 'closed';
        $count = $writer->executeStatement(
            sql: 'UPDATE kc_ai_agent_outbox SET status = ?, fence = ? WHERE tenant_key = ? AND invocation_key = ? AND attempt_id = ? AND request_hash = ? AND status IN (?, ?) AND fence <= ?',
            params: [$status, $next->fenceToken, $tenant, $invocation, $checkpoint->identity->attemptId, $checkpoint->binding->requestHash, $prior, $prior === 'pending' ? 'claimed' : $prior, $next->fenceToken],
            types: [1 => ParameterType::INTEGER->value, 8 => ParameterType::INTEGER->value],
        );
        if ($count !== 1) {
            throw QueryException::executeFailed();
        }
    }

    private static function enqueue(Connection $writer, CheckpointRecord $next, OutboxRecord $intent): void
    {
        [$tenant, $invocation] = self::keys($next->checkpoint);
        $count = $writer->executeStatement(
            sql: 'INSERT INTO kc_ai_agent_outbox (tenant_key, invocation_key, attempt_id, request_hash, dispatch_revision, fence, status) VALUES (?, ?, ?, ?, ?, ?, ?)',
            params: [$tenant, $invocation, $intent->attemptId, $intent->requestHash, $intent->dispatchRevision, $next->fenceToken, $intent->status],
            types: [4 => ParameterType::INTEGER->value, 5 => ParameterType::INTEGER->value],
        );
        if ($count !== 1) {
            throw QueryException::executeFailed();
        }
    }
}
