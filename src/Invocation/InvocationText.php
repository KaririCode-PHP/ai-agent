<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/**
 * The form of the texts that an invocation is made of (KC-AI-011, "Form of the values").
 *
 * A control character is refused. One database cuts a text at a NUL and another
 * one keeps it whole, and a line break lets one name look like two in a log.
 *
 * @internal
 */
final class InvocationText
{
    /** @param int<1, 512> $maximum the most characters, not bytes */
    public static function isBounded(string $value, int $maximum): bool
    {
        return preg_match('/\A[^\p{Cc}]{1,' . $maximum . '}\z/u', $value) === 1;
    }

    /** The unreserved characters of RFC 3986, so that a key needs no escaping anywhere. A UUID has this form. */
    public static function isKey(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9._~-]{16,255}\z/', $value) === 1;
    }

    public static function isDigest(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }
}
