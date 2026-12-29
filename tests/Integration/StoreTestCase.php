<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Enum\Disruption;
use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Enum\PersistenceOutcome;
use KaririCode\AI\Agent\Event\InvocationDisrupted;
use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\AI\Agent\Tests\Support\TestDatabase;
use KaririCode\AI\Agent\ValueObject\InvocationCheckpoint;
use KaririCode\AI\Agent\ValueObject\InvocationLimits;
use KaririCode\Database\Contract\Connection;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Workers of one database that share a clock. An effect may take 20 seconds, a lease is 30 long, and recovery asks 4 times. */
abstract class StoreTestCase extends TestCase
{
    protected int $now = 100;
    protected TestDatabase $db;

    /** @var Closure(): DateTimeImmutable the clock of every worker, which shows $now until a test replaces it */
    protected Closure $clock;

    /** @var list<object> what the listener of an executor got, and no test asked for yet */
    private array $reported = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->db = TestDatabase::create();
        $this->clock = fn(): DateTimeImmutable => new DateTimeImmutable('@' . $this->now);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->db->remove();
    }

    /** A refusal, an expiry and a conflict are answers. So a test that expects an event has to ask for it. */
    #[\Override]
    protected function assertPostConditions(): void
    {
        self::assertSame([], $this->reported);
    }

    final protected function listen(object $event): void
    {
        $this->reported[] = $event;
    }

    /** @param ?string $failureClass its name, and for one without a name what PHP calls it */
    final protected function assertReported(Disruption $reason, ?string $failureClass = null, string $invocation = 'inv-1', ?string $tenant = 'acme'): void
    {
        $event = array_shift($this->reported);
        self::assertInstanceOf(InvocationDisrupted::class, $event);
        self::assertSame([$reason, $failureClass, $invocation, $tenant], [$event->reason, $event->failureClass, $event->identity->invocationId, $event->tenantId]);
    }

    /** A worker of its own, with a session of its own. */
    final protected function worker(?EventDispatcherInterface $listener = null): DatabaseCheckpoints
    {
        return $this->store($this->db->open($listener));
    }

    final protected function store(Connection $session, int $reconciliations = 4): DatabaseCheckpoints
    {
        return new DatabaseCheckpoints(
            writer: $session,
            limits: new InvocationLimits(effectSeconds: 20, leaseSeconds: 30, reconciliations: $reconciliations),
            now: fn(): DateTimeImmutable => ($this->clock)(),
        );
    }

    /** Stores an invocation and brings it to $state, as the worker that holds it does. */
    final protected function bring(DatabaseCheckpoints $worker, InvocationState $state, Proposal $proposal = new Proposal()): InvocationCheckpoint
    {
        $held = $proposal->checkpoint();
        self::assertSame(PersistenceOutcome::Inserted, $worker->register($held));
        foreach (self::steps($state) as $next) {
            $held = $next === InvocationState::Running
                ? $worker->claim($held)?->running
                : $worker->commit($held, $next);
            self::assertNotNull($held);
        }
        self::assertSame($state, $held->state);

        return $held;
    }

    /** @return iterable<string, array{InvocationState}> */
    final public static function finalStates(): iterable
    {
        foreach (InvocationState::cases() as $state) {
            if ($state->isTerminal()) {
                yield $state->value => [$state];
            }
        }
    }

    /** @return list<InvocationState> the states between the proposal and this one, and this one */
    private static function steps(InvocationState $state): array
    {
        return match ($state) {
            InvocationState::Proposed => [],
            InvocationState::Authorized, InvocationState::Denied, InvocationState::CancelledLocal => [$state],
            InvocationState::Running => [InvocationState::Authorized, $state],
            default => [InvocationState::Authorized, InvocationState::Running, $state],
        };
    }
}
