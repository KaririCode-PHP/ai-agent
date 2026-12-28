<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;

/**
 * Durable checkpoint envelope carrying a monotonic worker fencing token (AI-005).
 * A worker holding a stale fenceToken cannot overwrite a newer checkpoint state.
 *
 * Preconditions: the fence token grows each time another worker takes over.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
 * use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
 * use KaririCode\AI\Agent\Invocation\InvocationIdentity;
 * use KaririCode\AI\Agent\Invocation\InvocationTarget;
 * use KaririCode\AI\Agent\Lifecycle\InvocationState;
 * use KaririCode\AI\Agent\Persistence\CheckpointRecord;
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
 * $record = new CheckpointRecord($checkpoint, fenceToken: 7);
 *
 * assert($record->checkpoint->state === InvocationState::Proposed && $record->fenceToken === 7);
 * ```
 *
 * References: KC-AI-011-R03, R07; ADR-AI-005.
 *
 * @api
 */
final readonly class CheckpointRecord
{
    public function __construct(
        public InvocationCheckpoint $checkpoint,
        public int $fenceToken,
    ) {}
}
