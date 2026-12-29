<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReconciliationRecordTest extends TestCase
{
    #[Test]
    public function saysWhetherTheEffectHappened(): void
    {
        $happened = ReconciliationRecord::happened('receipt-981');
        $absent = ReconciliationRecord::didNotHappen('provider log 7');

        self::assertSame([true, 'receipt-981'], [$happened?->happened, $happened?->reference]);
        self::assertSame([false, 'provider log 7'], [$absent?->happened, $absent?->reference]);
    }

    #[Test]
    public function acceptsTheLongestReference(): void
    {
        self::assertSame(str_repeat('é', 255), ReconciliationRecord::happened(str_repeat('é', 255))?->reference);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('invalid')]
    public function withoutAReferenceThereIsNoEvidence(string $reference): void
    {
        self::assertNull(ReconciliationRecord::happened($reference));
        self::assertNull(ReconciliationRecord::didNotHappen($reference));
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'only spaces' => ['   '];
        yield 'too long' => [str_repeat('a', 256)];
        yield 'with a NUL' => ["receipt\0-981"];
        yield 'with a line break' => ["receipt-981\n"];
        yield 'not UTF-8' => ["\xFF"];
    }
}
