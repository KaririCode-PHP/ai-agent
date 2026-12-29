<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;

/**
 * The stable codes of this library: one for each failure, in the block 5800–5899.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Exception\AgentCode;
 *
 * assert(AgentCode::InvalidLimit->value === 5800);
 * assert(AgentCode::prefix() === 'AIA');
 * ```
 *
 * References: kariricode/exception, CODE-BLOCKS.md.
 *
 * @experimental
 */
enum AgentCode: int implements ErrorCode
{
    case InvalidLimit = 5800;
    case OpenTransaction = 5801;
    case CorruptRecord = 5802;

    #[\Override]
    public static function prefix(): string
    {
        return 'AIA';
    }

    #[\Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(5800, 5899);
    }
}
