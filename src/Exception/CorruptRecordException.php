<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * A stored invocation is not the one that this library wrote.
 *
 * Nobody can say any more what was approved, so the library neither runs nor
 * ends the invocation. Calling again does not help: a person has to look at the row.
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
 * assert(CorruptRecordException::changedRow()->errorCode === AgentCode::CorruptRecord);
 * ```
 *
 * References: KC-AI-011-R03; ADR-002.
 *
 * @experimental
 */
final class CorruptRecordException extends RuntimeException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: AgentCode::CorruptRecord, message: $message);
    }

    public static function changedRow(): self
    {
        return new self('A row of kc_ai_agent_checkpoint is not the one that this library wrote.');
    }
}
