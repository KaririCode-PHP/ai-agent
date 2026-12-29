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
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('invalid')]
    public function refusesATextOfAnotherForm(string $action, string $resource, string $tool): void
    {
        self::assertNull(InvocationTarget::from(action: $action, resource: $resource, tool: $tool));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalid(): iterable
    {
        yield 'no action' => ['', 'resource', 'tool'];
        yield 'no resource' => ['action', '', 'tool'];
        yield 'no tool' => ['action', 'resource', ''];
        yield 'an action that is too long' => [str_repeat('😀', 129), 'resource', 'tool'];
        yield 'a resource that is too long' => ['action', str_repeat('a', 513), 'tool'];
        yield 'a tool that is too long' => ['action', 'resource', str_repeat('a', 129)];
        yield 'an action that is not UTF-8' => ["\xFF", 'resource', 'tool'];
        yield 'an action with a line break' => ["pay\nrefund", 'resource', 'tool'];
        yield 'a resource with a NUL' => ['action', "invoice/42\0", 'tool'];
        yield 'a tool with an escape character' => ['action', 'resource', "tool\x1B[2J"];
    }

    #[Test]
    public function acceptsTheLongestTexts(): void
    {
        $target = InvocationTarget::from(action: str_repeat('😀', 128), resource: str_repeat('é', 512), tool: str_repeat('ß', 128));

        self::assertSame([str_repeat('😀', 128), str_repeat('é', 512), str_repeat('ß', 128)], [$target?->action, $target?->resource, $target?->tool]);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('others')]
    public function isTheSameOnlyWhenAllThreeAre(string $action, string $resource, string $tool, bool $same): void
    {
        $target = InvocationTarget::from(action: 'invoice.pay', resource: 'invoice/42', tool: 'billing.pay_invoice');
        $other = InvocationTarget::from(action: $action, resource: $resource, tool: $tool);

        self::assertNotNull($target);
        self::assertNotNull($other);
        self::assertSame($same, $target->equals($other));
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function others(): iterable
    {
        yield 'the same' => ['invoice.pay', 'invoice/42', 'billing.pay_invoice', true];
        yield 'another action' => ['invoice.refund', 'invoice/42', 'billing.pay_invoice', false];
        yield 'another resource' => ['invoice.pay', 'invoice/43', 'billing.pay_invoice', false];
        yield 'another tool' => ['invoice.pay', 'invoice/42', 'billing.refund_invoice', false];
    }
}
