<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * A stored invocation is not the one that this library wrote.
 *
 * Nobody can say any more what was approved, so the library neither runs nor
 * ends the invocation. Calling again does not help: a person has to look at the row.
 * $tenantKey and $invocationKey are its columns tenant_key and invocation_key.
 *
 * Preconditions: built only by its named constructor.
 *
 * Thread-safety: belongs to the request that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Exception\AgentCode;
 * use KaririCode\AI\Agent\Exception\CorruptRecordException;
 *
 * $damaged = CorruptRecordException::changedRow(hash('sha256', 'acme'), hash('sha256', 'inv-1'));
 *
 * assert($damaged->errorCode === AgentCode::CorruptRecord);
 * assert($damaged->invocationKey === hash('sha256', 'inv-1'));
 * ```
 *
 * References: KC-AI-011-R03; ADR-002.
 *
 * @experimental
 */
final class CorruptRecordException extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly string $tenantKey,
        public readonly string $invocationKey,
    ) {
        parent::__construct(errorCode: AgentCode::CorruptRecord, message: $message);
    }

    public static function changedRow(string $tenantKey, string $invocationKey): self
    {
        return new self(
            message: 'A row of kc_ai_agent_checkpoint is not the one that this library wrote.',
            tenantKey: $tenantKey,
            invocationKey: $invocationKey,
        );
    }
}
