<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * The connection of the store is inside a transaction of the application, or
 * its session does not commit each statement by itself (autocommit is off).
 *
 * A rollback of that transaction would also undo what the store wrote, and an
 * effect would have run without a record. End the transaction first and leave
 * autocommit on, or give the store a connection of its own.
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
 * use KaririCode\AI\Agent\Exception\OpenTransactionException;
 *
 * assert(OpenTransactionException::beforeAWrite()->errorCode === AgentCode::OpenTransaction);
 * ```
 *
 * References: KC-AI-011-R03; ADR-002.
 *
 * @experimental
 */
final class OpenTransactionException extends ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: AgentCode::OpenTransaction, message: $message);
    }

    public static function beforeAWrite(): self
    {
        return new self('The store of invocations commits each write by itself: end the open transaction of its connection first, and leave autocommit on.');
    }
}
