<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\Integration\Database\StoredCheckpoint;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StoredCheckpointTest extends TestCase
{
    #[Test]
    public function theHashOfAStoredRowIsTheSameInEveryVersion(): void
    {
        // SHA-256 of the canonical JSON of the eleven columns, computed with Python.
        self::assertSame('1c8d97a22526318f31c11d7424dcff73305b4913f7c58594872299a71929b841', StoredCheckpoint::keys((new Proposal())->checkpoint())['binding_hash']);
    }

    #[Test]
    public function aRowBecomesTheRecordThatItWas(): void
    {
        $record = (new Proposal())->checkpoint()->stored(state: InvocationState::Unknown, revision: 3, fence: 2);

        self::assertEquals($record, StoredCheckpoint::restore(self::row()));
        self::assertSame('ledger-entry-77', StoredCheckpoint::restore([...self::row(), 'phase' => 'succeeded', 'reference' => 'ledger-entry-77'])->reference);
    }

    #[Test]
    public function aSessionMayReturnNumbersAsText(): void
    {
        $record = (new Proposal())->checkpoint()->stored(state: InvocationState::Unknown, revision: 3, fence: 2);

        self::assertEquals($record, StoredCheckpoint::restore([...self::row(), 'revision' => '3', 'fence' => '2', 'expires_at' => '1000000000']));
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('damages')]
    public function refusesARowThatItDidNotWrite(string $column, mixed $value): void
    {
        $this->expectException(CorruptRecordException::class);

        StoredCheckpoint::restore([...self::row(), $column => $value]);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function damages(): iterable
    {
        foreach (array_filter(self::row(), static fn(int|string|null $value): bool => $value !== null) as $column => $value) {
            yield "{$column} is missing" => [$column, null];
            yield "{$column} has another type" => [$column, \is_int($value) ? $value + 0.5 : 42];
        }
        foreach (['revision', 'fence', 'expires_at'] as $column) {
            yield "{$column} is negative" => [$column, -1];
            yield "{$column} is not a number" => [$column, 'three'];
            yield "{$column} is written in another way" => [$column, '03'];
        }
        yield 'an id that is not one' => ['invocation_id', "inv\n1"];
        yield 'a person that is not one' => ['actor_id', ''];
        yield 'a target that is not one' => ['target_tool', ''];
        yield 'a digest that is not one' => ['arguments_digest', 'abc'];
        yield 'a state that does not exist' => ['phase', 'finished'];
        yield 'a reference of another type' => ['reference', 77];
        yield 'another hash' => ['binding_hash', str_repeat('0', 64)];
    }

    /** @return array<string, int|string|null> */
    private static function row(): array
    {
        $record = (new Proposal())->checkpoint();

        return [...StoredCheckpoint::keys($record), ...StoredCheckpoint::proposal($record), 'phase' => 'unknown', 'revision' => 3, 'fence' => 2, 'reference' => null];
    }
}
