<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Integration\Database;

use DateTimeImmutable;
use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\InvocationCheckpoint;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
use KaririCode\AI\Agent\ValueObject\InvocationTarget;
use KaririCode\Serializer\Core\CanonicalJson;
use ReflectionClass;

/**
 * An invocation as a row of kc_ai_agent_checkpoint, and back.
 *
 * The columns of the proposal are written once. The hash over them shows a row
 * that was changed by hand or damaged. It does not stop somebody who can write
 * to the table, because that person can write the hash too.
 *
 * @internal
 */
final readonly class StoredCheckpoint
{
    /** @return array{tenant_key: string, invocation_key: string, replay_key: string, attempt_key: string, binding_hash: string} */
    public static function keys(InvocationCheckpoint $checkpoint): array
    {
        return [
            'tenant_key' => hash('sha256', $checkpoint->binding->tenantId),
            'invocation_key' => hash('sha256', $checkpoint->identity->invocationId),
            'replay_key' => hash('sha256', $checkpoint->identity->idempotencyKey),
            'attempt_key' => hash('sha256', $checkpoint->identity->attemptId),
            // As text, because canonical JSON refuses an integer that a double cannot hold, such as the year 9999.
            'binding_hash' => hash('sha256', CanonicalJson::of(array_map(strval(...), self::proposal($checkpoint)))),
        ];
    }

    /** @return array<string, int|string> what was proposed, in columns that never change */
    public static function proposal(InvocationCheckpoint $checkpoint): array
    {
        return [
            'tenant_id' => $checkpoint->binding->tenantId,
            'invocation_id' => $checkpoint->identity->invocationId,
            'correlation_id' => $checkpoint->identity->correlationId,
            'idempotency_key' => $checkpoint->identity->idempotencyKey,
            'attempt_id' => $checkpoint->identity->attemptId,
            'actor_id' => $checkpoint->binding->actorId,
            'target_action' => $checkpoint->binding->target->action,
            'target_resource' => $checkpoint->binding->target->resource,
            'target_tool' => $checkpoint->binding->target->tool,
            'arguments_digest' => $checkpoint->binding->argumentsDigest,
            'expires_at' => self::micros($checkpoint->binding->expiresAt),
        ];
    }

    /**
     * Builds the values without their rules. The hash says that this library wrote them, and a rule that is stricter
     * today does not make an old row unreadable (Specification §9.2).
     *
     * @param array<string, mixed> $row
     *
     * @throws CorruptRecordException
     */
    public static function restore(array $row): InvocationCheckpoint
    {
        $text = static fn(string $column): string => self::text($row[$column] ?? null) ?? throw CorruptRecordException::changedRow(...self::nameOf($row));
        $number = static fn(string $column): int => self::number($row[$column] ?? null) ?? throw CorruptRecordException::changedRow(...self::nameOf($row));

        $identity = self::build(InvocationIdentity::class, [
            'invocationId' => $text('invocation_id'),
            'correlationId' => $text('correlation_id'),
            'idempotencyKey' => $text('idempotency_key'),
            'attemptId' => $text('attempt_id'),
        ]);
        $target = self::build(InvocationTarget::class, [
            'action' => $text('target_action'),
            'resource' => $text('target_resource'),
            'tool' => $text('target_tool'),
        ]);
        $binding = self::build(AuthorizationBinding::class, [
            'actorId' => $text('actor_id'),
            'tenantId' => $text('tenant_id'),
            'target' => $target,
            'argumentsDigest' => $text('arguments_digest'),
            'expiresAt' => self::time($number('expires_at')),
        ]);
        $state = InvocationState::tryFrom($text('phase'));
        // A lease and an end exclude each other. Recovery would come back to such a row again and again.
        if ($state === null || $state->isTerminal() === isset($row['lease_until'])) {
            throw CorruptRecordException::changedRow(...self::nameOf($row));
        }

        $checkpoint = InvocationCheckpoint::proposed($identity, $binding)->stored(
            state: $state,
            revision: $number('revision'),
            fence: $number('fence'),
            reference: isset($row['reference']) ? $text('reference') : null,
        );
        foreach (self::keys($checkpoint) as $column => $expected) {
            if ($text($column) !== $expected) {
                throw CorruptRecordException::changedRow(...self::nameOf($row));
            }
        }

        return $checkpoint;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param array<string, DateTimeImmutable|InvocationTarget|string> $properties
     *
     * @return T
     */
    private static function build(string $class, array $properties): object
    {
        $type = new ReflectionClass($class);
        $value = $type->newInstanceWithoutConstructor();
        foreach ($properties as $name => $content) {
            $type->getProperty($name)->setRawValue($value, $content);
        }

        return $value;
    }

    public static function micros(DateTimeImmutable $at): int
    {
        return (int) $at->format('Uu');
    }

    private static function time(int $micros): DateTimeImmutable
    {
        return DateTimeImmutable::createFromTimestamp(intdiv($micros, 1_000_000))->setMicrosecond($micros % 1_000_000);
    }

    /** The library stores UTF-8 alone, and the hash is not defined over anything else. */
    private static function text(mixed $value): ?string
    {
        return \is_string($value) && preg_match('//u', $value) === 1 ? $value : null;
    }

    /** A session can be set to return every number as text. */
    private static function number(mixed $value): ?int
    {
        if (\is_string($value) && (string) (int) $value === $value) {
            $value = (int) $value;
        }

        return \is_int($value) && $value >= 0 ? $value : null;
    }

    /**
     * What a person needs to find the row.
     *
     * @param array<string, mixed> $row
     *
     * @return array{tenantKey: string, invocationKey: string}
     */
    private static function nameOf(array $row): array
    {
        return [
            'tenantKey' => self::text($row['tenant_key'] ?? null) ?? '',
            'invocationKey' => self::text($row['invocation_key'] ?? null) ?? '',
        ];
    }
}
