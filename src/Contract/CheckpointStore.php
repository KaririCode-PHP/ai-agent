<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Contract;

use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Enum\PersistenceOutcome;
use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\ValueObject\Dispatch;
use KaririCode\AI\Agent\ValueObject\InvocationCheckpoint;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;

/**
 * Keeps the invocations of an InvocationExecutor. One store is one worker.
 *
 * An application builds a store and hands it to the executor. It does not call
 * the methods and does not write a store of its own: they are internal and can
 * change in every version.
 *
 * A worker holds the invocation that it stored or took over. Each of its
 * writes renews its lease, and nobody takes the invocation over before the
 * lease ends. A worker that lost an invocation changes nothing in it any more.
 *
 * Null means that nothing was written: another worker was faster, or the
 * lifecycle does not allow the change. A failure of the storage is an
 * exception, and then nobody knows whether the change was written. Load the
 * invocation and compare: the same change sent again is refused like the change
 * of a worker that was too slow.
 *
 * Preconditions: no transaction of the application is open on the connection
 * of the store, because each write is committed before its method returns.
 *
 * Thread-safety: several stores work on the same invocations at the same time.
 * One store belongs to one process.
 *
 * Side effects: reads and writes the storage.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Contract\CheckpointStore;
 * use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
 * use KaririCode\AI\Agent\ValueObject\InvocationLimits;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $store = new DatabaseCheckpoints($connection, new InvocationLimits(), static fn () => new DateTimeImmutable());
 * assert($store instanceof CheckpointStore);   // the first argument of an InvocationExecutor
 * ```
 *
 * References: KC-AI-011-R03, R07; ADR-002.
 *
 * @experimental
 */
interface CheckpointStore
{
    /**
     * Stores a new invocation under its idempotency key, and this worker holds
     * it. Replayed means that the same request holds the key already: see
     * holder(). Conflict means that another request holds it, or that the
     * invocation id or the attempt id is used.
     *
     * @internal
     *
     * @phpstan-impure
     */
    public function register(InvocationCheckpoint $proposed): PersistenceOutcome;

    /**
     * The invocation that holds the key of a proposal for the same request.
     * When another request holds the key the answer is null, because it can
     * belong to another person.
     *
     * @internal
     */
    public function holder(InvocationCheckpoint $proposed): ?InvocationCheckpoint;

    /**
     * The stored invocation, also after its authorization expired.
     *
     * @internal
     */
    public function load(string $tenantId, string $invocationId): ?InvocationCheckpoint;

    /**
     * Writes the next step of an invocation that this worker holds. A claim and
     * evidence are not steps: they have methods of their own.
     *
     * @param ?string $reference an id that the effect returned, which proves how it ended: 1 to 255 characters, none of them a control character
     *
     * @internal
     *
     * @phpstan-impure
     */
    public function commit(InvocationCheckpoint $held, InvocationState $next, ?string $reference = null): ?InvocationCheckpoint;

    /**
     * Claims the dispatch of an authorized invocation that this worker holds.
     * Without a Dispatch the effect must not run.
     *
     * @internal
     *
     * @phpstan-impure
     */
    public function claim(InvocationCheckpoint $authorized): ?Dispatch;

    /**
     * Takes over what another worker left, after its lease: the invocation that
     * waits longest. What was not claimed ends as not sent; what was claimed
     * becomes unknown. Each time is one pass, and after the last pass nobody
     * takes the invocation any more. Null means that nothing is left for now.
     *
     * @internal
     *
     * @phpstan-impure
     *
     * @throws CorruptRecordException the next one is damaged; it moves back, and a later call goes on with the others
     */
    public function takeOver(): ?InvocationCheckpoint;

    /**
     * Ends an unknown invocation with evidence. It does not matter which worker
     * brings it, nor how old its record is. An end never changes: evidence that
     * comes later is kept, also when it says the opposite.
     *
     * @internal
     *
     * @phpstan-impure
     */
    public function reconcile(InvocationCheckpoint $unknown, ReconciliationRecord $evidence): PersistenceOutcome;
}
