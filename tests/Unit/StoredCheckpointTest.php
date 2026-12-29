<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\Integration\Database\StoredCheckpoint;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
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
        self::assertSame('ec35b79b417ef6025d17b8a68ba6157f70a50fbf2d6408aa4cc7c744e1fb0e56', StoredCheckpoint::keys((new Proposal())->checkpoint())['binding_hash']);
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
    public function aRowThatARuleOfTodayWouldRefuseIsStillRead(): void
    {
        $old = [
            'idempotency_key' => 'invoice-42',
            'actor_id' => str_repeat('a', 129),
            'target_tool' => "billing\npay",
        ];
        self::assertNull(InvocationIdentity::from(invocationId: 'inv-1', correlationId: 'question-7', idempotencyKey: $old['idempotency_key'], attemptId: 'attempt-1'));
        $columns = [...StoredCheckpoint::proposal((new Proposal())->checkpoint()), ...$old];
        ksort($columns);

        $record = StoredCheckpoint::restore([
            ...self::row(),
            ...$columns,
            'replay_key' => hash('sha256', $old['idempotency_key']),
            'binding_hash' => hash('sha256', json_encode(array_map(strval(...), $columns), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        ]);

        self::assertSame(array_values($old), [$record->identity->idempotencyKey, $record->binding->actorId, $record->binding->target->tool]);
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
        yield 'another id' => ['invocation_id', 'inv-2'];
        yield 'a person that is not text' => ['actor_id', "\xFF"];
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
