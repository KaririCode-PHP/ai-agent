<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Invocation\InvocationIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InvocationIdentityTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('invalid')]
    public function refusesAnIdThatIsMissingOrTooLong(string $id, string $correlation, string $key, string $attempt): void
    {
        self::assertNull(InvocationIdentity::from(invocationId: $id, correlationId: $correlation, idempotencyKey: $key, attemptId: $attempt));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function invalid(): iterable
    {
        yield 'missing invocation' => ['', 'corr', 'key', 'attempt'];
        yield 'missing correlation' => ['id', '', 'key', 'attempt'];
        yield 'missing key' => ['id', 'corr', '', 'attempt'];
        yield 'missing attempt' => ['id', 'corr', 'key', ''];
        yield 'oversized invocation' => [str_repeat('a', 129), 'corr', 'key', 'attempt'];
        yield 'oversized correlation' => ['id', str_repeat('a', 129), 'key', 'attempt'];
        yield 'oversized key' => ['id', 'corr', str_repeat('a', 256), 'attempt'];
        yield 'oversized attempt' => ['id', 'corr', 'key', str_repeat('a', 129)];
    }

    #[Test]
    public function acceptsIdsOfTheLongestLength(): void
    {
        $identity = InvocationIdentity::from(
            invocationId: str_repeat('😀', 128),
            correlationId: str_repeat('é', 128),
            idempotencyKey: str_repeat('a', 255),
            attemptId: str_repeat('a', 128),
        );

        self::assertSame(str_repeat('😀', 128), $identity?->invocationId);
        self::assertSame(str_repeat('é', 128), $identity->correlationId);
        self::assertSame(str_repeat('a', 255), $identity->idempotencyKey);
        self::assertSame(str_repeat('a', 128), $identity->attemptId);
    }
}
