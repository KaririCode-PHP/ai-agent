<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use KaririCode\Database\Exception\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/** What evidence does to an invocation: INVOCATION_LIFECYCLE.md, "Evidence". */
final class EvidenceTest extends StoreTestCase
{
    #[Test]
    #[DataProvider('evidence')]
    public function evidenceEndsAnUnknownInvocationWhoeverBringsIt(InvocationObservation $says, InvocationState $end): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        $worker = $this->worker();

        self::assertSame(PersistenceOutcome::Saved, $worker->reconcile($unknown, self::receipt($says)));
        $ended = $worker->load('acme', 'inv-1');
        self::assertSame([$end, 'receipt-981'], [$ended?->state, $ended?->reference]);
    }

    /** @return iterable<string, array{InvocationObservation, InvocationState}> */
    public static function evidence(): iterable
    {
        yield 'it happened' => [InvocationObservation::ReconciledSuccess, InvocationState::Succeeded];
        yield 'it did not happen' => [InvocationObservation::ReconciledAbsence, InvocationState::Failed];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('held')]
    public function evidenceEndsNothingThatAWorkerStillHolds(InvocationState $state): void
    {
        $held = $this->bring($this->worker(), $state);

        self::assertSame(PersistenceOutcome::Conflict, $this->worker()->reconcile($held, self::receipt(InvocationObservation::ReconciledSuccess)));
        self::assertEquals($held, $this->worker()->load('acme', 'inv-1'));
    }

    /** @return iterable<string, array{InvocationState}> */
    public static function held(): iterable
    {
        yield 'proposed' => [InvocationState::Proposed];
        yield 'authorized' => [InvocationState::Authorized];
        yield 'running' => [InvocationState::Running];
    }

    #[Test]
    #[Group('fail-closed')]
    public function evidenceThatCannotBeKeptEndsNothing(): void
    {
        $unknown = $this->bring($this->worker(), InvocationState::Unknown);
        $this->db->open()->executeStatement('DROP TABLE kc_ai_agent_resolution');

        try {
            $this->worker()->reconcile($unknown, self::receipt(InvocationObservation::ReconciledSuccess));
            self::fail('Evidence that was not kept does not end an invocation.');
        } catch (QueryException) {
            self::assertEquals($unknown, $this->worker()->load('acme', 'inv-1'));
        }
    }

    private static function receipt(InvocationObservation $says, string $reference = 'receipt-981'): ReconciliationRecord
    {
        return ReconciliationRecord::resolve($says, $reference) ?? throw new \LogicException('The evidence of the test is not a valid one.');
    }
}
