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

        self::assertSame([30, 60], [$limits->effectSeconds, $limits->leaseSeconds]);
    }

    #[Test]
    public function acceptsTheShortestAndTheLongestTimes(): void
    {
        self::assertSame(2, (new InvocationLimits(effectSeconds: 1, leaseSeconds: 2))->leaseSeconds);
        self::assertSame(86_400, (new InvocationLimits(effectSeconds: 86_399, leaseSeconds: 86_400))->leaseSeconds);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('refused')]
    public function refusesALeaseThatCanEndBeforeTheEffect(int $effectSeconds, int $leaseSeconds, string $because): void
    {
        $this->expectException(InvalidLimitException::class);
        $this->expectExceptionMessage($because);
        new InvocationLimits(effectSeconds: $effectSeconds, leaseSeconds: $leaseSeconds);
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function refused(): iterable
    {
        yield 'no time for the effect' => [0, 60, 'effectSeconds goes from 1 to 86399.'];
        yield 'an effect of a whole day' => [86_400, 86_401, 'effectSeconds goes from 1 to 86399.'];
        yield 'a lease as long as the effect' => [30, 30, 'leaseSeconds goes from 31 to 86400.'];
        yield 'a lease shorter than the effect' => [30, 29, 'leaseSeconds goes from 31 to 86400.'];
        yield 'a lease longer than a day' => [30, 86_401, 'leaseSeconds goes from 31 to 86400.'];
    }
}
