<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use DateTimeImmutable;
use KaririCode\Serializer\Core\CanonicalJson;
use KaririCode\Serializer\Exception\UnencodableDataException;
use KaririCode\Serializer\ValueObject\JsonObject;

/**
 * An effect that a model proposed: what to do, with which arguments, and until when it may start.
 *
 * It is a request and not a permission, and it does not say who asks. The
 * arguments are a copy, so nobody can change them between the decision and the
 * effect. The digest is that of the copy.
 *
 * Preconditions: the arguments hold only what JSON holds without a change: at
 * most 512 levels of arrays and JsonObject, text in UTF-8, true, false, null,
 * and numbers that a double holds exactly. The expiry is not before 1970. Other
 * ones give null. A PHP array that is a list is a JSON array, and so is an empty
 * one: give a JsonObject where a tool needs {}.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
 * use KaririCode\AI\Agent\ValueObject\InvocationProposal;
 * use KaririCode\AI\Agent\ValueObject\InvocationTarget;
 *
 * $identity = InvocationIdentity::from(
 *     invocationId: 'inv-1',
 *     correlationId: 'question-7',
 *     idempotencyKey: 'invoice-42-42-42-42',
 *     attemptId: 'attempt-1',
 * );
 * $target = InvocationTarget::from(action: 'invoice.pay', resource: 'invoice/42', tool: 'billing.pay_invoice');
 * $propose = static fn (array $arguments) => InvocationProposal::from(
 *     identity: $identity,
 *     target: $target,
 *     arguments: $arguments,
 *     expiresAt: new DateTimeImmutable('+5 minutes'),
 * );
 *
 * $proposal = $propose(['invoice' => '42', 'cents' => 9900]);
 * assert($proposal?->argumentsDigest === hash('sha256', '{"cents":9900,"invoice":"42"}'));
 *
 * // JSON has no such number
 * assert($propose(['cents' => INF]) === null);
 * ```
 *
 * References: KC-AI-011-R02, R06; ADR-002; RFC 8785.
 *
 * @experimental
 */
final readonly class InvocationProposal
{
    /** @param array<string, mixed> $arguments */
    private function __construct(
        public InvocationIdentity $identity,
        public InvocationTarget $target,
        public array $arguments,
        public string $argumentsDigest,
        public DateTimeImmutable $expiresAt,
    ) {}

    /** @param array<string, mixed> $arguments */
    public static function from(InvocationIdentity $identity, InvocationTarget $target, array $arguments, DateTimeImmutable $expiresAt): ?self
    {
        // The store counts from 1970. An earlier time is a value that nobody set, such as a zero date.
        if ($expiresAt->getTimestamp() < 0) {
            return null;
        }

        try {
            $json = CanonicalJson::of(new JsonObject($arguments));
        } catch (UnencodableDataException) {
            return null;
        }

        return new self(
            identity: $identity,
            target: $target,
            arguments: array_map(self::copy(...), $arguments),
            argumentsDigest: hash('sha256', $json),
            expiresAt: $expiresAt,
        );
    }

    /** The same value without PHP references. The canonical JSON has shown that it is plain data and how deep it is. */
    private static function copy(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map(self::copy(...), $value),
            $value instanceof JsonObject => new JsonObject(array_map(self::copy(...), $value->members)),
            default => $value,
        };
    }
}
