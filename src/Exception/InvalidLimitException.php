<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A limit that is out of its range. It is a mistake of the configuration.
 *
 * Preconditions: built only by its named constructors.
 *
 * Thread-safety: belongs to the request that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Exception\AgentCode;
 * use KaririCode\AI\Agent\Exception\InvalidLimitException;
 * use KaririCode\AI\Agent\ValueObject\InvocationLimits;
 *
 * try {
 *     new InvocationLimits(effectSeconds: 0);
 * } catch (InvalidLimitException $refused) {
 *     assert($refused->errorCode === AgentCode::InvalidLimit);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-011-R01.
 *
 * @experimental
 */
final class InvalidLimitException extends ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: AgentCode::InvalidLimit, message: $message);
    }

    public static function effectOutOfRange(): self
    {
        return new self('effectSeconds is at least 1 and less than a day.');
    }

    public static function leaseOutOfRange(): self
    {
        return new self('leaseSeconds is longer than effectSeconds and at most a day.');
    }

    public static function reconciliationsOutOfRange(): self
    {
        return new self('reconciliations is at least 1 and at most 100.');
    }
}
