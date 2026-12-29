<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\ValueObject\EffectOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EffectOutcomeTest extends TestCase
{
    #[Test]
    #[DataProvider('outcomes')]
    public function saysHowTheEffectEnded(EffectOutcome $outcome, InvocationState $state, mixed $result, ?string $reference): void
    {
        self::assertSame([$state, $result, $reference], [$outcome->state, $outcome->result, $outcome->reference]);
    }

    /** @return iterable<string, array{EffectOutcome, InvocationState, mixed, ?string}> */
    public static function outcomes(): iterable
    {
        yield 'it happened' => [EffectOutcome::succeeded('Paid.', 'receipt-981'), InvocationState::Succeeded, 'Paid.', 'receipt-981'];
        yield 'it did not happen' => [EffectOutcome::failed('Declined.', 'decline-7'), InvocationState::Failed, 'Declined.', 'decline-7'];
        yield 'the provider cancelled it' => [EffectOutcome::cancelled('Cancelled.', 'cancel-3'), InvocationState::CancelledRemote, 'Cancelled.', 'cancel-3'];
        yield 'nobody knows' => [EffectOutcome::unknown('The provider did not answer.'), InvocationState::Unknown, 'The provider did not answer.', null];
        yield 'it has nothing to say' => [EffectOutcome::succeeded(null), InvocationState::Succeeded, null, null];
    }

    #[Test]
    #[DataProvider('references')]
    public function leavesOutAReferenceThatTheStoreCannotKeep(string $reference, bool $isKept): void
    {
        self::assertSame($isKept ? $reference : null, EffectOutcome::succeeded('Paid.', $reference)->reference);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function references(): iterable
    {
        yield 'the shortest one' => ['7', true];
        yield 'the longest one' => [str_repeat('é', 255), true];
        yield 'nothing' => ['', false];
        yield 'one character too many' => [str_repeat('é', 256), false];
        yield 'a line break' => ["receipt\n981", false];
        yield 'a text that is not UTF-8' => ["\xFF", false];
    }
}
