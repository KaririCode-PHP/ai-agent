<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Exception\InvalidLimitException;
use KaririCode\AI\Agent\ValueObject\InvocationLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InvocationLimitsTest extends TestCase
{
    #[Test]
    public function theLeaseIsLongerThanTheEffectByDefault(): void
    {
        $limits = new InvocationLimits();

        self::assertSame([30, 60, 14], [$limits->effectSeconds, $limits->leaseSeconds, $limits->reconciliations]);
    }

    #[Test]
    public function acceptsTheSmallestAndTheLargestValues(): void
    {
        $smallest = new InvocationLimits(effectSeconds: 1, leaseSeconds: 2, reconciliations: 1);
        $largest = new InvocationLimits(effectSeconds: 86_399, leaseSeconds: 86_400, reconciliations: 100);

        self::assertSame([2, 1], [$smallest->leaseSeconds, $smallest->reconciliations]);
        self::assertSame([86_400, 100], [$largest->leaseSeconds, $largest->reconciliations]);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('refused')]
    public function refusesWhatIsOutOfRange(int $effectSeconds, int $leaseSeconds, int $reconciliations, string $limit): void
    {
        $this->expectException(InvalidLimitException::class);
        $this->expectExceptionMessage("] {$limit} is");
        new InvocationLimits(effectSeconds: $effectSeconds, leaseSeconds: $leaseSeconds, reconciliations: $reconciliations);
    }

    /** @return iterable<string, array{int, int, int, string}> */
    public static function refused(): iterable
    {
        yield 'no time for the effect' => [0, 60, 14, 'effectSeconds'];
        yield 'an effect of a whole day' => [86_400, 86_401, 14, 'effectSeconds'];
        yield 'a lease as long as the effect' => [30, 30, 14, 'leaseSeconds'];
        yield 'a lease shorter than the effect' => [30, 29, 14, 'leaseSeconds'];
        yield 'a lease longer than a day' => [30, 86_401, 14, 'leaseSeconds'];
        yield 'nobody ever asks' => [30, 60, 0, 'reconciliations'];
        yield 'more than anybody asks' => [30, 60, 101, 'reconciliations'];
    }

    #[Test]
    #[DataProvider('holds')]
    public function eachPassOfRecoveryAfterTheFirstHoldsTwiceAsLong(int $fence, int $seconds): void
    {
        self::assertSame($seconds, (new InvocationLimits())->leaseSecondsOf($fence));
    }

    /** @return iterable<string, array{int, int}> */
    public static function holds(): iterable
    {
        yield 'the worker that stored the request' => [1, 60];
        yield 'the first pass' => [2, 60];
        yield 'the second pass' => [3, 120];
        yield 'the third pass' => [4, 240];
        yield 'the last pass that is shorter than a day' => [12, 61_440];
        yield 'the next one' => [13, 86_400];
        yield 'the last pass that a limit allows' => [101, 86_400];
    }

    /** INVOCATION_LIFECYCLE.md, "Recovery", states both times. */
    #[Test]
    public function theDefaultsAskForAboutThreeAndAHalfDays(): void
    {
        $limits = new InvocationLimits();
        $after = static fn(int $passes): int => array_sum(array_map($limits->leaseSecondsOf(...), range(1, $passes)));

        self::assertEqualsWithDelta(8.5, $after(10) / 3_600, 0.1);
        self::assertEqualsWithDelta(3.5, $after($limits->reconciliations) / 86_400, 0.1);
    }
}
