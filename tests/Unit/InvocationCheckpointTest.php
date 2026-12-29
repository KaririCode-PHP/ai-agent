<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InvocationCheckpointTest extends TestCase
{
    #[Test]
    public function aFactLeadsToTheNextRecordOfTheSameInvocation(): void
    {
        $proposed = (new Proposal())->checkpoint();
        $next = $proposed->after(InvocationObservation::AuthorizationVerified);

        self::assertSame([InvocationState::Proposed, 0, 1], [$proposed->state, $proposed->revision, $proposed->fence]);
        self::assertNotNull($next);
        self::assertSame([InvocationState::Authorized, 1, 1], [$next->state, $next->revision, $next->fence]);
        self::assertSame([$proposed->identity, $proposed->binding], [$next->identity, $next->binding]);
    }

    #[Test]
    public function aFactCanNameWhatProvesIt(): void
    {
        $running = (new Proposal())->checkpoint()->stored(state: InvocationState::Running, revision: 2, fence: 1);

        self::assertSame('ledger-entry-77', $running->after(InvocationObservation::CompletionVerified, 'ledger-entry-77')?->reference);
        self::assertNull($running->after(InvocationObservation::CompletionVerified)?->reference);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aFactThatDoesNotFitLeadsNowhere(): void
    {
        self::assertNull((new Proposal())->checkpoint()->after(InvocationObservation::CompletionVerified));
    }

    #[Test]
    #[DataProvider('takeovers')]
    public function anotherWorkerKnowsOnlyWhetherTheDispatchWasClaimed(InvocationState $left, ?InvocationState $taken): void
    {
        $record = (new Proposal())->checkpoint()->stored(state: $left, revision: 5, fence: 3);
        $next = $record->takenOver();

        self::assertSame($taken, $next?->state);
        self::assertSame($taken === null ? [null, null] : [6, 4], [$next?->revision, $next?->fence]);
    }

    /** @return iterable<string, array{InvocationState, ?InvocationState}> */
    public static function takeovers(): iterable
    {
        yield 'proposed' => [InvocationState::Proposed, InvocationState::CancelledLocal];
        yield 'authorized' => [InvocationState::Authorized, InvocationState::CancelledLocal];
        yield 'running' => [InvocationState::Running, InvocationState::Unknown];
        yield 'unknown' => [InvocationState::Unknown, InvocationState::Unknown];
        yield 'succeeded' => [InvocationState::Succeeded, null];
        yield 'failed' => [InvocationState::Failed, null];
        yield 'denied' => [InvocationState::Denied, null];
        yield 'cancelled here' => [InvocationState::CancelledLocal, null];
        yield 'cancelled by the provider' => [InvocationState::CancelledRemote, null];
    }
}
