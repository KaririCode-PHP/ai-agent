<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Invocation\InvocationRevision;

/**
 * Durable tenant-scoped checkpoint and atomic outbox port (AI-005).
 *
 * Implementations MUST persist the checkpoint transition and any accompanying
 * OutboxRecord inside a single database transaction and enforce fencing so a
 * stale worker cannot overwrite a newer revision or fenceToken.
 *
 * Preconditions: the tenant of each record was authenticated by the host.
 *
 * Thread-safety: an implementation refuses a stale revision or fence token.
 *
 * Side effects: writes a transition and its outbox record in one transaction.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
 * use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
 * use KaririCode\AI\Agent\Invocation\InvocationIdentity;
 * use KaririCode\AI\Agent\Invocation\InvocationRevision;
 * use KaririCode\AI\Agent\Invocation\InvocationTarget;
 * use KaririCode\AI\Agent\Persistence\CheckpointRecord;
 * use KaririCode\AI\Agent\Persistence\CheckpointStore;
 * use KaririCode\AI\Agent\Persistence\OutboxRecord;
 * use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
 * use KaririCode\Contract\Context\ContextStorage;
 * use KaririCode\Contract\Security\Identity;
 *
 * $ana = new class implements Identity {
 *     public string $subject = 'ana';
 *     public array $roles = [], $scopes = [], $claims = ['tenant_id' => 'acme'];
 *     public function hasRole(string $role): bool { return false; }
 *     public function hasScope(string $scope): bool { return false; }
 *     public function hasAnyRole(string ...$roles): bool { return false; }
 *     public function hasAllScopes(string ...$scopes): bool { return false; }
 *     public function claim(string $key, mixed $default = null): mixed
 *     {
 *         return $this->claims[$key] ?? $default;
 *     }
 *     public function isAnonymous(): bool { return false; }
 * };
 * $context = new class implements ContextStorage {
 *     private array $values = [];
 *     public function store(string $type, object $value): void { $this->values[$type] = $value; }
 *     public function find(string $type): ?object { return $this->values[$type] ?? null; }
 *     public function clear(): void { $this->values = []; }
 * };
 * $context->store(Identity::class, $ana);
 *
 * $now = static fn () => new DateTimeImmutable('2026-12-28 12:00:00');
 * $digest = hash('sha256', '{"cents":990}');
 * $target = InvocationTarget::fromDigest('refund', 'order/42', 'refund_order', $digest);
 * $binding = AuthorizationBinding::capture($context, $target, $now()->modify('+5 minutes'), $now());
 * assert($binding !== null);
 * $identity = InvocationIdentity::from('inv-42', 'request-7', 'refund-order-42', 'attempt-1');
 * $checkpoint = InvocationCheckpoint::proposed($identity, $binding);
 *
 * $store = new class implements CheckpointStore {
 *     private array $records = [];
 *     public function register(InvocationCheckpoint $checkpoint, int $fenceToken): PersistenceOutcome
 *     {
 *         $key = $checkpoint->binding->tenantId . '/' . $checkpoint->identity->invocationId;
 *         if (isset($this->records[$key])) {
 *             return PersistenceOutcome::Replayed;
 *         }
 *         $this->records[$key] = new CheckpointRecord($checkpoint, $fenceToken);
 *         return PersistenceOutcome::Inserted;
 *     }
 *     public function commitTransition(CheckpointRecord $next, InvocationRevision $expectedRevision,
 *         ?OutboxRecord $outbox = null): PersistenceOutcome
 *     {
 *         return PersistenceOutcome::Denied;   // this sketch of a store only registers
 *     }
 *     public function load(string $tenantId, string $invocationId): ?CheckpointRecord
 *     {
 *         return $this->records["$tenantId/$invocationId"] ?? null;
 *     }
 * };
 *
 * assert($store->register($checkpoint, 1) === PersistenceOutcome::Inserted);
 * assert($store->load('acme', 'inv-42')?->fenceToken === 1);
 * assert($store->load('globex', 'inv-42') === null);   // another tenant sees nothing
 * ```
 *
 * References: KC-AI-011-R03, R07; ADR-AI-005.
 *
 * @api
 */
interface CheckpointStore
{
    /** @phpstan-impure */
    public function register(InvocationCheckpoint $checkpoint, int $fenceToken): PersistenceOutcome;

    /** @phpstan-impure */
    public function commitTransition(
        CheckpointRecord $next,
        InvocationRevision $expectedRevision,
        ?OutboxRecord $outbox = null,
    ): PersistenceOutcome;

    public function load(string $tenantId, string $invocationId): ?CheckpointRecord;
}
