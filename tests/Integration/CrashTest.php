<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use KaririCode\AI\Agent\Lifecycle\InvocationState;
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
    public function whoComesLaterKnowsWhatIsStoredAndNothingElse(?InvocationState $stored, ?InvocationState $end): void
    {
        Child::run(function () use ($stored): void {
            if ($stored !== null) {
                $this->bring($this->worker(), $stored);
            }
            Child::die();
        })->wait();
        $this->now = 5_000;   // the lease ended, and the authorization expired

        $worker = $this->worker();
        $left = $worker->load('acme', 'inv-1');
        self::assertSame($stored, $left?->state);
        if ($left !== null) {
            $worker->takeOver($left);
        }
        self::assertSame($end, $worker->load('acme', 'inv-1')?->state);
    }

    /** @return iterable<string, array{?InvocationState, ?InvocationState}> */
    public static function deaths(): iterable
    {
        yield 'before it stored the request' => [null, null];
        yield 'before the policy answered' => [InvocationState::Proposed, InvocationState::CancelledLocal];
        yield 'before the claim' => [InvocationState::Authorized, InvocationState::CancelledLocal];
        yield 'after the claim' => [InvocationState::Running, InvocationState::Unknown];
        yield 'when nobody knew the outcome' => [InvocationState::Unknown, InvocationState::Unknown];
        yield 'after the end' => [InvocationState::Succeeded, InvocationState::Succeeded];
    }
}
