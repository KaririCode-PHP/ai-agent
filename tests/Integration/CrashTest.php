<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use KaririCode\AI\Agent\Tests\Support\AfterStatement;
use KaririCode\AI\Agent\Tests\Support\Process\Child;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/** A process dies, and another one goes on with the ids alone: INVOCATION_LIFECYCLE.md, "After a crash". */
#[Group('fail-closed')]
#[Group('process')]
final class CrashTest extends StoreTestCase
{
    #[Test]
    #[DataProvider('deaths')]
    public function whoComesLaterFindsTheLastStepThatWasStored(int $lastStatement, ?InvocationState $stored, ?InvocationState $end): void
    {
        Child::run(function () use ($lastStatement): void {
            if ($lastStatement === 0) {
                Child::die();
            }

            $evidence = ReconciliationRecord::happened('receipt-981');
            $worker = $this->worker(new AfterStatement($lastStatement, Child::die(...)));
            $unknown = $this->bring($worker, InvocationState::Unknown);
            self::assertNotNull($evidence);
            $worker->reconcile($unknown, $evidence);
        })->wait();
        $this->now = 5_000;   // the lease ended, and the authorization expired

        $worker = $this->worker();
        $left = $worker->load('acme', 'inv-1');
        self::assertSame($stored, $left?->state);
        if ($left !== null) {
            $worker->takeOver($left);
        }
        self::assertSame($end, $worker->load('acme', 'inv-1')?->state);
        self::assertEquals($end === InvocationState::Succeeded ? 1 : 0, $this->db->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_agent_evidence')->fetchOne());
    }

    /** @return iterable<string, array{int, ?InvocationState, ?InvocationState}> */
    public static function deaths(): iterable
    {
        yield 'before it stored the request' => [0, null, null];
        yield 'after the request' => [1, InvocationState::Proposed, InvocationState::CancelledLocal];
        yield 'after the answer of the policy' => [2, InvocationState::Authorized, InvocationState::CancelledLocal];
        yield 'after the claim' => [3, InvocationState::Running, InvocationState::Unknown];
        yield 'after it wrote that nobody knows' => [4, InvocationState::Unknown, InvocationState::Unknown];
        foreach (range(5, 10) as $statement) {
            yield "in the transaction of the evidence, after statement {$statement}" => [$statement, InvocationState::Unknown, InvocationState::Unknown];
        }
        yield 'after the evidence' => [11, InvocationState::Succeeded, InvocationState::Succeeded];
    }
}
