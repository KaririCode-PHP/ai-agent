<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InvocationIdentityTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('invalid')]
    public function refusesAnIdOfAnotherForm(string $id, string $correlation, string $key, string $attempt): void
    {
        self::assertNull(InvocationIdentity::from(invocationId: $id, correlationId: $correlation, idempotencyKey: $key, attemptId: $attempt));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function invalid(): iterable
    {
        $key = 'invoice-42-42-42-42';
        foreach (['missing' => '', 'too long' => str_repeat('a', 129), 'not UTF-8' => "\xFF", 'with a NUL' => "a\0b", 'with a line break' => "a\nb", 'with DEL' => "a\x7F", 'with a C1 control' => "a\u{85}"] as $what => $value) {
            yield "invocation {$what}" => [$value, 'corr', $key, 'attempt'];
            yield "correlation {$what}" => ['id', $value, $key, 'attempt'];
            yield "attempt {$what}" => ['id', 'corr', $key, $value];
        }
        foreach (['missing' => '', 'too short' => str_repeat('a', 15), 'too long' => str_repeat('a', 256), 'with a space' => 'invoice 42 42 42 42', 'with a slash' => 'invoice/42/42/42/42', 'with a line break at its end' => "{$key}\n", 'with a letter outside ASCII' => 'invoice-42-42-42-é'] as $what => $value) {
            yield "key {$what}" => ['id', 'corr', $value, 'attempt'];
        }
    }

    #[Test]
    public function acceptsTheLongestIds(): void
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

    #[Test]
    public function acceptsTheShortestIdsAndEveryCharacterOfAKey(): void
    {
        $identity = InvocationIdentity::from(invocationId: '7', correlationId: ' ', idempotencyKey: 'AZaz09._~-AZaz09', attemptId: '0');

        self::assertSame(['7', ' ', 'AZaz09._~-AZaz09', '0'], [$identity?->invocationId, $identity?->correlationId, $identity?->idempotencyKey, $identity?->attemptId]);
    }
}
