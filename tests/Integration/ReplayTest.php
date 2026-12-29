<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\Database\Exception\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/** What the store answers to a key that it knows: INVOCATION_LIFECYCLE.md, "A request that comes again". */
final class ReplayTest extends StoreTestCase
{
    #[Test]
    #[DataProvider('states')]
    public function theSameRequestFindsTheInvocationThatHoldsItsKey(InvocationState $state): void
    {
        $held = $this->bring($this->worker(), $state);
        $again = (new Proposal(invocation: 'inv-2', attempt: 'attempt-2', expiresAt: 2_000))->checkpoint();

        self::assertSame(PersistenceOutcome::Replayed, $this->worker()->register($again));
        self::assertEquals($held, $this->worker()->holder($again));
        self::assertNull($this->worker()->load('acme', 'inv-2'));
    }

    /** @return iterable<string, array{InvocationState}> */
    public static function states(): iterable
    {
        foreach (InvocationState::cases() as $state) {
            yield $state->value => [$state];
        }
    }

    #[Test]
    public function theHolderNamesWhatProvesItsEnd(): void
    {
        $worker = $this->worker();
        $worker->commit($this->bring($worker, InvocationState::Running), InvocationObservation::CompletionVerified, 'ledger-entry-77');

        self::assertSame('ledger-entry-77', $this->worker()->holder((new Proposal(invocation: 'inv-2', attempt: 'attempt-2'))->checkpoint())?->reference);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('conflicts')]
    public function nothingElseIsTheSameRequest(Proposal $other): void
    {
        $held = $this->bring($this->worker(), InvocationState::Proposed);

        self::assertSame(PersistenceOutcome::Conflict, $this->worker()->register($other->checkpoint()));
        self::assertNull($this->worker()->holder($other->checkpoint()));
        self::assertEquals($held, $this->worker()->load('acme', 'inv-1'));
        self::assertEquals(1, $this->db->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_agent_checkpoint')->fetchOne());
    }

    /** @return iterable<string, array{Proposal}> */
    public static function conflicts(): iterable
    {
        yield 'the key for other arguments' => [new Proposal(invocation: 'inv-2', attempt: 'attempt-2', arguments: '{"invoice":"43"}')];
        yield 'the key for another person' => [new Proposal(invocation: 'inv-2', attempt: 'attempt-2', person: 'eve')];
        yield 'an invocation id that is used' => [new Proposal(key: 'pay-invoice-42-0002', attempt: 'attempt-2')];
        yield 'an attempt id that is used' => [new Proposal(invocation: 'inv-2', key: 'pay-invoice-42-0002')];
    }

    #[Test]
    public function aTenantDoesNotUseUpTheIdsOfAnotherOne(): void
    {
        $this->bring($this->worker(), InvocationState::Succeeded);
        $globex = (new Proposal(tenant: 'globex'))->checkpoint();

        self::assertNull($this->worker()->holder($globex));
        self::assertSame(PersistenceOutcome::Inserted, $this->worker()->register($globex));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aHolderThatSomebodyChangedIsNoAnswer(): void
    {
        $this->bring($this->worker(), InvocationState::Succeeded);
        $this->db->open()->executeStatement("UPDATE kc_ai_agent_checkpoint SET arguments_digest = 'x'");

        $this->expectException(CorruptRecordException::class);
        $this->worker()->register((new Proposal(invocation: 'inv-2', attempt: 'attempt-2'))->checkpoint());
    }

    #[Test]
    #[Group('fail-closed')]
    public function anInsertThatFailedForAnotherReasonIsNotARequestThatCameAgain(): void
    {
        $this->db->open()->executeStatement('ALTER TABLE kc_ai_agent_checkpoint DROP COLUMN correlation_id');

        $this->expectException(QueryException::class);
        $this->worker()->register((new Proposal())->checkpoint());
    }
}
