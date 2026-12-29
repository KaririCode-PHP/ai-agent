<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\Dispatch;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Invocation\PreDispatchDecision;
use KaririCode\AI\Agent\Invocation\PreDispatchGate;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Persistence\CheckpointStore;
use KaririCode\AI\Agent\Tests\Support\CallbackPolicy;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PreDispatchGateTest extends TestCase
{
    private int $now = 100;
    private int $claims = 0;

    #[Test]
    public function letsTheEffectRunWhenEverythingFits(): void
    {
        $policy = new CallbackPolicy(static fn(): bool => true);

        self::assertSame(PreDispatchDecision::Authorized, $this->decide(policy: $policy));
        self::assertSame([1, 1], [$policy->calls, $this->claims]);
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesWhatThePolicyRefusesNow(): void
    {
        self::assertSame(PreDispatchDecision::PolicyDenied, $this->decide(policy: new CallbackPolicy(static fn(): bool => false)));
        self::assertSame(0, $this->claims);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('others')]
    public function refusesAnythingButWhatWasApproved(Proposal $live): void
    {
        $policy = new CallbackPolicy(static fn(): bool => true);

        self::assertSame(PreDispatchDecision::BindingMismatch, $this->decide(policy: $policy, live: $live));
        self::assertSame([0, 0], [$policy->calls, $this->claims]);
    }

    /** @return iterable<string, array{Proposal}> */
    public static function others(): iterable
    {
        yield 'another person' => [new Proposal(person: 'eve')];
        yield 'another tenant' => [new Proposal(tenant: 'globex')];
        yield 'other arguments' => [new Proposal(arguments: '{"invoice":"43"}')];
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesAnAuthorizationThatExpired(): void
    {
        $policy = new CallbackPolicy(static fn(): bool => true);
        $this->now = 1_000;

        self::assertSame(PreDispatchDecision::BindingMismatch, $this->decide(policy: $policy));
        self::assertSame([0, 0], [$policy->calls, $this->claims]);
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesBeforeTheClaimWhatChangedWhileThePolicyDecided(): void
    {
        $slow = new CallbackPolicy(function (): bool {
            $this->now = 1_000;

            return true;
        });

        self::assertSame(PreDispatchDecision::BindingMismatch, $this->decide(policy: $slow));
        self::assertSame(0, $this->claims);
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesWhatExpiredWhileTheDispatchWasClaimed(): void
    {
        $claim = function (InvocationCheckpoint $running): Dispatch {
            $this->now = 1_000;

            return new Dispatch($running, new DateTimeImmutable('@2000'));
        };

        self::assertSame(PreDispatchDecision::BindingMismatch, $this->decide(claim: $claim));
        self::assertSame(1, $this->claims);
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesWhenTheClaimUsedUpTheTimeOfTheEffect(): void
    {
        $claim = function (InvocationCheckpoint $running): Dispatch {
            $this->now = 120;

            return new Dispatch($running, new DateTimeImmutable('@120'));
        };

        self::assertSame(PreDispatchDecision::DeadlinePassed, $this->decide(claim: $claim));
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesWhatThisWorkerDidNotClaim(): void
    {
        self::assertSame(PreDispatchDecision::NotClaimed, $this->decide(claim: static fn(): null => null));
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesWhenThePolicyFails(): void
    {
        $policy = new CallbackPolicy(static fn(): bool => throw new \RuntimeException('The policy server is down.'));

        self::assertSame(PreDispatchDecision::AuthorityUnavailable, $this->decide(policy: $policy));
        self::assertSame(0, $this->claims);
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesWhenTheStoreFails(): void
    {
        self::assertSame(PreDispatchDecision::AuthorityUnavailable, $this->decide(claim: static fn(): never => throw new \RuntimeException('The database is down.')));
    }

    #[Test]
    #[Group('fail-closed')]
    public function refusesWhenTheClockFails(): void
    {
        self::assertSame(PreDispatchDecision::AuthorityUnavailable, $this->decide(now: static fn(): never => throw new \RuntimeException('The clock is not there.')));
        self::assertSame(0, $this->claims);
    }

    /**
     * @param (Closure(InvocationCheckpoint): ?Dispatch)|null $claim
     * @param (Closure(): DateTimeImmutable)|null $now
     */
    private function decide(?CallbackPolicy $policy = null, ?Closure $claim = null, ?Proposal $live = null, ?Closure $now = null): PreDispatchDecision
    {
        $authorized = (new Proposal())->checkpoint()->after(InvocationObservation::AuthorizationVerified);
        self::assertNotNull($authorized);
        $claim ??= static fn(InvocationCheckpoint $running): Dispatch => new Dispatch($running, new DateTimeImmutable('@120'));
        $now ??= fn(): DateTimeImmutable => new DateTimeImmutable('@' . $this->now);
        $store = $this->createMock(CheckpointStore::class);
        $store->method('claim')->willReturnCallback(function (InvocationCheckpoint $given) use ($authorized, $claim): ?Dispatch {
            self::assertSame($authorized, $given);
            ++$this->claims;

            return $claim($authorized);
        });
        $gate = new PreDispatchGate(policy: $policy ?? new CallbackPolicy(static fn(): bool => true), store: $store, now: $now);

        return $gate->authorize($authorized, ($live ?? new Proposal())->recheck($now));
    }
}
