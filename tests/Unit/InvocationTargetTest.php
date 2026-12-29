<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\ValueObject\InvocationTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InvocationTargetTest extends TestCase
{
    private const string DIGEST = 'bb3fabc4c555f0601ec17de4a73f086c92a06e2cd97d6e29a2e4fdfa75cce9b1';

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('invalidTargets')]
    public function refusesMalformedBoundaries(string $action, string $resource, string $tool, string $digest): void
    {
        self::assertNull(InvocationTarget::fromDigest(action: $action, resource: $resource, tool: $tool, argumentsDigest: $digest));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function invalidTargets(): iterable
    {
        yield 'action missing' => ['', 'resource', 'tool', self::DIGEST];
        yield 'resource missing' => ['action', '', 'tool', self::DIGEST];
        yield 'tool missing' => ['action', 'resource', '', self::DIGEST];
        yield 'action oversized' => [str_repeat('a', 129), 'resource', 'tool', self::DIGEST];
        yield 'resource oversized' => ['action', str_repeat('a', 513), 'tool', self::DIGEST];
        yield 'tool oversized' => ['action', 'resource', str_repeat('a', 129), self::DIGEST];
        yield 'invalid Unicode' => ["\xFF", 'resource', 'tool', self::DIGEST];
        yield 'very long Unicode' => [str_repeat('😀', 129), 'resource', 'tool', self::DIGEST];
        yield 'action with a line break' => ["pay\nrefund", 'resource', 'tool', self::DIGEST];
        yield 'resource with a NUL' => ['action', "invoice/42\0", 'tool', self::DIGEST];
        yield 'tool with an escape character' => ['action', 'resource', "tool\x1B[2J", self::DIGEST];
        yield 'short digest' => ['action', 'resource', 'tool', str_repeat('a', 63)];
        yield 'long digest' => ['action', 'resource', 'tool', str_repeat('a', 65)];
        yield 'uppercase digest' => ['action', 'resource', 'tool', strtoupper(self::DIGEST)];
        yield 'linefeed digest' => ['action', 'resource', 'tool', substr(self::DIGEST, 0, 63) . "\n"];
        yield 'nonhex digest' => ['action', 'resource', 'tool', str_repeat('x', 64)];
    }

    #[Test]
    public function acceptsInclusiveUnicodeCharacterLimits(): void
    {
        $target = InvocationTarget::fromDigest(
            action: str_repeat('😀', 128),
            resource: str_repeat('😀', 512),
            tool: str_repeat('😀', 128),
            argumentsDigest: self::DIGEST,
        );
        self::assertNotNull($target);
        self::assertSame(str_repeat('😀', 128), $target->action);
        self::assertSame(str_repeat('😀', 512), $target->resource);
        self::assertSame(str_repeat('😀', 128), $target->tool);
        self::assertTrue($target->equals($target));
    }
}
