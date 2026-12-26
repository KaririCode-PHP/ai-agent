<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/** Character and digest bounds from the invocation wire contract. @internal */
final class InvocationText
{
    public static function isBounded(string $value, int $maximum): bool
    {
        return $value !== ''
            && \strlen($value) <= $maximum * 4
            && mb_check_encoding($value, 'UTF-8')
            && mb_strlen($value, 'UTF-8') <= $maximum;
    }

    public static function isDigest(string $value): bool
    {
        return \strlen($value) === 64 && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }
}
