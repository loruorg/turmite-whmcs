<?php

declare(strict_types=1);

namespace Turmite\Whmcs;

/**
 * Checks the signature of a payment update (IPN).
 */
final class Signature
{
    private const TOLERANCE = 300;

    /**
     * The header holds `v1=` and the hex HMAC-SHA256 of "<timestamp>.<raw body>". It can hold more than one value,
     * separated by commas. One match is sufficient.
     */
    public static function verify(string $body, string $timestamp, string $header, #[\SensitiveParameter] string $secret, ?int $now = null): bool
    {
        if ($secret === '' || preg_match('/^\d{1,12}$/D', $timestamp) !== 1) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $timestamp) > self::TOLERANCE) {
            return false;
        }
        $expected = 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        $match = false;
        foreach (explode(',', $header) as $value) {
            $match = hash_equals($expected, trim($value)) || $match;
        }

        return $match;
    }
}
