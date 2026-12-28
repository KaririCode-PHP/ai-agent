<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/**
 * Atomic single-dispatch fencing port preventing duplicate execution across
 * concurrent workers or replays (AI-004).
 *
 * Implementations MUST guarantee via durable CAS or unique-key insert that
 * at most one caller receives true for a given attempt key bound to a requestHash.
 *
 * Preconditions: the attempt key names one attempt of the bound request.
 *
 * Thread-safety: an implementation gives true to one caller only, across
 * processes.
 *
 * Side effects: a successful claim is recorded durably.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
 * use KaririCode\AI\Agent\Invocation\DispatchClaim;
 * use KaririCode\AI\Agent\Invocation\InvocationTarget;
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
 *
 * // in production: a unique-key insert, so that two workers cannot both win
 * $claim = new class implements DispatchClaim {
 *     private array $taken = [];
 *     public function claim(AuthorizationBinding $binding, string $attemptKey): bool
 *     {
 *         $key = "$binding->requestHash/$attemptKey";
 *         return isset($this->taken[$key]) ? false : $this->taken[$key] = true;
 *     }
 * };
 *
 * assert($claim->claim($binding, 'attempt-1'));
 * assert(!$claim->claim($binding, 'attempt-1'));   // a replay does not dispatch again
 * ```
 *
 * References: KC-AI-011-R07.
 *
 * @api
 */
interface DispatchClaim
{
    /** @phpstan-impure */
    public function claim(AuthorizationBinding $binding, string $attemptKey): bool;
}
