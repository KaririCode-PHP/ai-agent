<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
use KaririCode\AI\Agent\Invocation\AuthorizationPolicy;
use KaririCode\AI\Agent\Invocation\DispatchClaim;
use KaririCode\AI\Agent\Invocation\InvocationRecheck;
use KaririCode\AI\Agent\Invocation\InvocationTarget;
use KaririCode\AI\Agent\Invocation\PreDispatchDecision;
use KaririCode\AI\Agent\Invocation\PreDispatchGate;
use KaririCode\AI\Agent\Lifecycle\InvocationLifecycle;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Tests\Support\SyntheticIdentity;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PreDispatchGateTest extends TestCase
{
    private const string DIGEST = 'bb3fabc4c555f0601ec17de4a73f086c92a06e2cd97d6e29a2e4fdfa75cce9b1';
    private const string T0 = '2026-12-27T10:00:00Z';
    private const string EXPIRY = '2026-12-27T10:05:00Z';

    #[Test]
    #[Group('fail-closed')]
    public function refusesWhenPermissionRevokedAfterApproval(): void
    {
        $allowed = true;
        $policy = new CallbackPolicy(static function () use (&$allowed): bool {
            return $allowed;
        });
        $claim = new InMemoryDispatchClaim();
        $clock = static fn(): DateTimeImmutable => new DateTimeImmutable(self::T0);
        $gate = new PreDispatchGate($policy, $claim, $clock);
        $binding = $this->binding('tenant_alpha', self::DIGEST);
        $recheck = new InvocationRecheck($this->context('actor_1', 'tenant_alpha'), $this->target(self::DIGEST), $clock);

        $allowed = false;

        self::assertSame(PreDispatchDecision::PolicyDenied, $gate->authorize($binding, $recheck, 'att-1'));
        self::assertSame(1, $policy->calls);
        self::assertSame(0, $claim->attempts);
    }

    #[Test]
    public function reevaluatesWhenPolicyChangesAfterApproval(): void
    {
        $allow = false;
        $policy = new CallbackPolicy(static function () use (&$allow): bool {
            return $allow;
        });
        $claim = new InMemoryDispatchClaim();
        $clock = static fn(): DateTimeImmutable => new DateTimeImmutable(self::T0);
        $gate = new PreDispatchGate($policy, $claim, $clock);
        $binding = $this->binding('tenant_alpha', self::DIGEST);
        $recheck = new InvocationRecheck($this->context('actor_1', 'tenant_alpha'), $this->target(self::DIGEST), $clock);

        self::assertSame(PreDispatchDecision::PolicyDenied, $gate->authorize($binding, $recheck, 'att-1'));
        $allow = true;
        self::assertSame(PreDispatchDecision::Authorized, $gate->authorize($binding, $recheck, 'att-1'));
        self::assertSame(2, $policy->calls);
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesExpiredAuthorization(): void
    {
        $policy = new CallbackPolicy(static fn(): bool => true);
        $claim = new InMemoryDispatchClaim();
        $clock = static fn(): DateTimeImmutable => new DateTimeImmutable(self::EXPIRY);
        $gate = new PreDispatchGate($policy, $claim, $clock);
        $binding = $this->binding('tenant_alpha', self::DIGEST);
        $recheck = new InvocationRecheck($this->context('actor_1', 'tenant_alpha'), $this->target(self::DIGEST), $clock);

        self::assertSame(PreDispatchDecision::BindingMismatch, $gate->authorize($binding, $recheck, 'att-1'));
        self::assertSame(0, $policy->calls);
        self::assertSame(0, $claim->attempts);
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesModifiedArgumentsAndDivergentTenant(): void
    {
        $policy = new CallbackPolicy(static fn(): bool => true);
        $claim = new InMemoryDispatchClaim();
        $clock = static fn(): DateTimeImmutable => new DateTimeImmutable(self::T0);
        $gate = new PreDispatchGate($policy, $claim, $clock);
        $binding = $this->binding('tenant_alpha', self::DIGEST);

        $modifiedArgs = new InvocationRecheck($this->context('actor_1', 'tenant_alpha'), $this->target(str_repeat('c', 64)), $clock);
        $otherTenant = new InvocationRecheck($this->context('actor_1', 'tenant_beta'), $this->target(self::DIGEST), $clock);

        self::assertSame(PreDispatchDecision::BindingMismatch, $gate->authorize($binding, $modifiedArgs, 'att-1'));
        self::assertSame(PreDispatchDecision::BindingMismatch, $gate->authorize($binding, $otherTenant, 'att-2'));
        self::assertSame(0, $policy->calls);
        self::assertSame(0, $claim->attempts);
    }

    #[Test]
    #[Group('fail-closed')]
    public function failsClosedWhenPolicyOrClaimAuthorityUnavailable(): void
    {
        $clock = static fn(): DateTimeImmutable => new DateTimeImmutable(self::T0);
        $binding = $this->binding('tenant_alpha', self::DIGEST);
        $recheck = new InvocationRecheck($this->context('actor_1', 'tenant_alpha'), $this->target(self::DIGEST), $clock);

        $brokenPolicy = new PreDispatchGate(
            new CallbackPolicy(static fn(): bool => throw new \RuntimeException('policy down')),
            new InMemoryDispatchClaim(),
            $clock,
        );
        $brokenClaim = new PreDispatchGate(
            new CallbackPolicy(static fn(): bool => true),
            new FailingDispatchClaim(),
            $clock,
        );

        self::assertSame(PreDispatchDecision::AuthorityUnavailable, $brokenPolicy->authorize($binding, $recheck, 'att-1'));
        self::assertSame(PreDispatchDecision::AuthorityUnavailable, $brokenClaim->authorize($binding, $recheck, 'att-1'));
    }

    #[Test]
    public function concurrentWorkersAndReplayAllowAtMostOneDispatch(): void
    {
        $policy = new CallbackPolicy(static fn(): bool => true);
        $claim = new InMemoryDispatchClaim();
        $clock = static fn(): DateTimeImmutable => new DateTimeImmutable(self::T0);
        $gate = new PreDispatchGate($policy, $claim, $clock);
        $binding = $this->binding('tenant_alpha', self::DIGEST);
        $recheck = new InvocationRecheck($this->context('actor_1', 'tenant_alpha'), $this->target(self::DIGEST), $clock);

        $worker1 = $gate->authorize($binding, $recheck, 'inv-1:att-1');
        $worker2 = $gate->authorize($binding, $recheck, 'inv-1:att-1');
        $replay = $gate->authorize($binding, $recheck, 'inv-1:att-1');

        self::assertSame(PreDispatchDecision::Authorized, $worker1);
        self::assertSame(PreDispatchDecision::AlreadyClaimed, $worker2);
        self::assertSame(PreDispatchDecision::AlreadyClaimed, $replay);
    }

    #[Test]
    public function failureAfterDispatchRequiresReconciliationAndBlocksRetryOnSameAttempt(): void
    {
        $policy = new CallbackPolicy(static fn(): bool => true);
        $claim = new InMemoryDispatchClaim();
        $clock = static fn(): DateTimeImmutable => new DateTimeImmutable(self::T0);
        $gate = new PreDispatchGate($policy, $claim, $clock);
        $binding = $this->binding('tenant_alpha', self::DIGEST);
        $recheck = new InvocationRecheck($this->context('actor_1', 'tenant_alpha'), $this->target(self::DIGEST), $clock);

        self::assertSame(PreDispatchDecision::Authorized, $gate->authorize($binding, $recheck, 'inv-1:att-1'));
        $lifecycle = new InvocationLifecycle();
        self::assertSame(InvocationState::Unknown, $lifecycle->next(InvocationState::Running, InvocationObservation::OutcomeUncertain));
        self::assertSame(PreDispatchDecision::AlreadyClaimed, $gate->authorize($binding, $recheck, 'inv-1:att-1'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function expiryDuringPolicyRefusesBeforeClaim(): void
    {
        $now = new DateTimeImmutable(self::T0);
        $clock = static function () use (&$now): DateTimeImmutable {
            return $now;
        };
        $policy = new CallbackPolicy(static function () use (&$now): bool {
            $now = new DateTimeImmutable(self::EXPIRY);

            return true;
        });
        $claim = new InMemoryDispatchClaim();
        $gate = new PreDispatchGate(policy: $policy, claim: $claim, now: $clock);
        $binding = $this->binding('tenant_alpha', self::DIGEST);
        $recheck = new InvocationRecheck(context: $this->context('actor_1', 'tenant_alpha'), target: $this->target(self::DIGEST), now: $clock);
        self::assertSame(PreDispatchDecision::BindingMismatch, $gate->authorize(binding: $binding, recheck: $recheck, attemptKey: 'att-1'));
        self::assertSame(0, $claim->attempts);
    }

    #[Test]
    #[Group('fail-closed')]
    public function expiryDuringClaimPreservesReceiptWithoutExecutionPermit(): void
    {
        $claim = new InMemoryDispatchClaim();
        $clock = static fn(): DateTimeImmutable => new DateTimeImmutable($claim->attempts === 0 ? self::T0 : self::EXPIRY);
        $policy = new CallbackPolicy(static fn(): bool => true);
        $gate = new PreDispatchGate(policy: $policy, claim: $claim, now: $clock);
        $binding = $this->binding('tenant_alpha', self::DIGEST);
        $recheck = new InvocationRecheck(context: $this->context('actor_1', 'tenant_alpha'), target: $this->target(self::DIGEST), now: $clock);
        self::assertSame(PreDispatchDecision::BindingMismatch, $gate->authorize(binding: $binding, recheck: $recheck, attemptKey: 'att-1'));
        self::assertSame(1, $claim->attempts);
        self::assertFalse($claim->claim($binding, 'att-1'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function unavailableBindingClockFailsClosed(): void
    {
        $clock = static fn(): DateTimeImmutable => throw new \RuntimeException('clock unavailable');
        $claim = new InMemoryDispatchClaim();
        $gate = new PreDispatchGate(policy: new CallbackPolicy(static fn(): bool => true), claim: $claim, now: $clock);
        $binding = $this->binding('tenant_alpha', self::DIGEST);
        $recheck = new InvocationRecheck(context: $this->context('actor_1', 'tenant_alpha'), target: $this->target(self::DIGEST), now: $clock);
        self::assertSame(PreDispatchDecision::AuthorityUnavailable, $gate->authorize(binding: $binding, recheck: $recheck, attemptKey: 'att-1'));
        self::assertSame(0, $claim->attempts);
    }

    private function binding(string $tenant, string $digest): AuthorizationBinding
    {
        $binding = AuthorizationBinding::capture(
            context: $this->context('actor_1', $tenant),
            target: $this->target($digest),
            expiresAt: new DateTimeImmutable(self::EXPIRY),
            at: new DateTimeImmutable(self::T0),
        );
        self::assertNotNull($binding);

        return $binding;
    }

    private function target(string $digest): InvocationTarget
    {
        $target = InvocationTarget::fromDigest('write', 'invoice_1', 'invoice.write', $digest);
        self::assertNotNull($target);

        return $target;
    }

    private function context(string $actor, string $tenant): ContextStorage
    {
        $context = $this->createMock(ContextStorage::class);
        $context->expects(self::any())->method('find')->with(Identity::class)->willReturn(new SyntheticIdentity($actor, $tenant));

        return $context;
    }
}

final class CallbackPolicy implements AuthorizationPolicy
{
    public int $calls = 0;

    /** @param \Closure(): bool $decision */
    public function __construct(private readonly \Closure $decision) {}

    #[\Override]
    public function allows(AuthorizationBinding $binding, DateTimeImmutable $at): bool
    {
        ++$this->calls;

        return ($this->decision)();
    }
}

final class InMemoryDispatchClaim implements DispatchClaim
{
    public int $attempts = 0;

    /** @var array<string, string> */
    private array $claimed = [];

    #[\Override]
    public function claim(AuthorizationBinding $binding, string $attemptKey): bool
    {
        ++$this->attempts;
        if (isset($this->claimed[$attemptKey])) {
            return false;
        }
        $this->claimed[$attemptKey] = $binding->requestHash;

        return true;
    }
}

final class FailingDispatchClaim implements DispatchClaim
{
    #[\Override]
    public function claim(AuthorizationBinding $binding, string $attemptKey): bool
    {
        throw new \RuntimeException('claim store down');
    }
}
