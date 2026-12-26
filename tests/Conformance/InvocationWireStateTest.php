<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Conformance;

use KaririCode\AI\Agent\Lifecycle\InvocationState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InvocationWireStateTest extends TestCase
{
    #[Test]
    public function stateSetMatchesThePinnedWireContract(): void
    {
        $schema = file_get_contents(__DIR__ . '/../../schemas/invocation.json');
        self::assertNotFalse($schema);
        $decoded = json_decode($schema, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['properties'] ?? null);
        self::assertIsArray($decoded['properties']['state'] ?? null);
        self::assertIsArray($decoded['properties']['state']['enum'] ?? null);

        $states = array_map(static fn(InvocationState $state): string => $state->value, InvocationState::cases());
        self::assertSame($decoded['properties']['state']['enum'], $states);
    }
}
