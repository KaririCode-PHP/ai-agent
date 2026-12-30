<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use KaririCode\AI\Agent\Exception\InvalidLimitException;

/**
 * How long an effect may take, how long a worker keeps an invocation, and how often recovery asks for evidence.
 *
 * The lease is always longer than the effect. Otherwise another worker could
 * take the invocation over while the effect still has time. The difference is
 * the time for the writes before and after the effect.
 *
 * Recovery holds an invocation for one lease the first time, and each time
 * after that twice as long as before, at most a day. After the last time the
 * invocation waits for a person. With the defaults that is about three and a
 * half days after the crash.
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
 * assert($limits->leaseSeconds === 30 && $limits->reconciliations === 14);
 *
 * try {
 *     new InvocationLimits(effectSeconds: 30, leaseSeconds: 30);
 * } catch (InvalidLimitException $refused) {
 *     assert(str_contains($refused->getMessage(), 'leaseSeconds is longer than effectSeconds'));
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KC-AI-011-R01, R05; ADR-002.
 *
 * @experimental
 */
final readonly class InvocationLimits
{
    private const int DAY = 86_400;

    /**
     * @param int $effectSeconds   how long an effect may take, counted from the claim of its dispatch
     * @param int $leaseSeconds    how long a worker keeps an invocation after each of its writes; then another one may take it over
     * @param int $reconciliations how often recovery takes an invocation over and asks for evidence, 1 to 100 times
     *
     * @throws InvalidLimitException
     */
    public function __construct(
        public int $effectSeconds = 30,
        public int $leaseSeconds = 60,
        public int $reconciliations = 14,
    ) {
        if ($effectSeconds < 1 || $effectSeconds >= self::DAY) {
            throw InvalidLimitException::effectOutOfRange();
        }

        if ($leaseSeconds <= $effectSeconds || $leaseSeconds > self::DAY) {
            throw InvalidLimitException::leaseOutOfRange();
        }

        if ($reconciliations < 1 || $reconciliations > 100) {
            throw InvalidLimitException::reconciliationsOutOfRange();
        }
    }

    /**
     * How long the worker with this fence keeps an invocation. The fence is 1 for the worker that stored the request, and
     * each pass of recovery raises it by one.
     *
     * @internal
     */
    public function leaseSecondsOf(int $fence): int
    {
        $seconds = $this->leaseSeconds;
        for ($pass = 2; $pass < $fence; ++$pass) {
            $seconds = min($seconds * 2, self::DAY);
        }

        return $seconds;
    }
}
