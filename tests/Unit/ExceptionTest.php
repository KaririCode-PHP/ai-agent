<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\Exception\InvalidLimitException;
use KaririCode\AI\Agent\Exception\OpenTransactionException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ExceptionTest extends TestCase
{
    #[Test]
    public function eachFailureNamesItsCodeAndWhatFailed(): void
    {
        self::assertSame('[AIA_5800] effectSeconds is at least 1 and less than a day.', InvalidLimitException::effectOutOfRange()->getMessage());
        self::assertSame('[AIA_5800] leaseSeconds is longer than effectSeconds and at most a day.', InvalidLimitException::leaseOutOfRange()->getMessage());
        self::assertSame('[AIA_5800] reconciliations is at least 1 and at most 100.', InvalidLimitException::reconciliationsOutOfRange()->getMessage());
        self::assertSame(
            '[AIA_5801] The store of invocations commits each write by itself: end the open transaction of its connection first, and leave autocommit on.',
            OpenTransactionException::beforeAWrite()->getMessage(),
        );
        self::assertSame(
            '[AIA_5802] A row of kc_ai_agent_checkpoint is not the one that this library wrote.',
            CorruptRecordException::changedRow('tenant', 'invocation')->getMessage(),
        );
    }
}
