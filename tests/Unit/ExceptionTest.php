<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\Exception\InvalidLimitException;
use KaririCode\AI\Agent\Exception\OpenTransactionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

final class ExceptionTest extends TestCase
{
    #[Test]
    #[DataProvider('failures')]
    public function namesItsCodeAndWhatFailed(Throwable $failure, string $message): void
    {
        self::assertSame($message, $failure->getMessage());
    }

    /** @return iterable<string, array{Throwable, string}> */
    public static function failures(): iterable
    {
        yield 'limit' => [
            InvalidLimitException::outOfRange(limit: 'leaseSeconds', least: 31, most: 86_400),
            '[AIA_5800] leaseSeconds goes from 31 to 86400.',
        ];
        yield 'transaction' => [
            OpenTransactionException::beforeAWrite(),
            '[AIA_5801] The store of invocations commits each write by itself: end the open transaction of its connection first.',
        ];
        yield 'record' => [
            CorruptRecordException::changedRow(),
            '[AIA_5802] A row of kc_ai_agent_checkpoint is not the one that this library wrote.',
        ];
    }
}
