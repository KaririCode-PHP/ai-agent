<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use KaririCode\AI\Agent\Exception\InvalidLimitException;

/**
 * How long an effect may take, and how long a worker keeps an invocation.
 *
 * The lease is always longer than the effect. Otherwise another worker could
 * take the invocation over while the effect still has time. The difference is
 * the time for the writes before and after the effect.
 *
 * Preconditions: each limit is in its range.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Exception\InvalidLimitException;
 * use KaririCode\AI\Agent\ValueObject\InvocationLimits;
 *
 * $limits = new InvocationLimits(effectSeconds: 10, leaseSeconds: 30);
 * assert($limits->effectSeconds === 10 && $limits->leaseSeconds === 30);
 *
 * try {
 *     new InvocationLimits(effectSeconds: 30, leaseSeconds: 30);
 * } catch (InvalidLimitException $refused) {
 *     assert(str_contains($refused->getMessage(), 'leaseSeconds is longer than effectSeconds'));
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-011-R01; ADR-002.
 *
 * @experimental
 */
final readonly class InvocationLimits
{
    private const int DAY = 86_400;

    /**
     * @param int $effectSeconds how long an effect may take, counted from the claim of its dispatch
     * @param int $leaseSeconds  how long a worker keeps an invocation after each of its writes; then another one may take it over
     *
     * @throws InvalidLimitException
     */
    public function __construct(public int $effectSeconds = 30, public int $leaseSeconds = 60)
    {
        if ($effectSeconds < 1 || $effectSeconds >= self::DAY) {
            throw InvalidLimitException::effectOutOfRange();
        }

        if ($leaseSeconds <= $effectSeconds || $leaseSeconds > self::DAY) {
            throw InvalidLimitException::leaseOutOfRange();
        }
    }
}
