<?php

namespace App\Support\Security;

/**
 * Authenticator-app codes (L238.1): TOTP of RFC 6238 over HOTP of RFC 4226, with `hash_hmac` and no
 * library. Six digits, a 30-second step, SHA-1 (what every authenticator app reads from an otpauth
 * URI); one step either side is accepted for clock drift, and a step already used is refused, so a
 * code seen over someone's shoulder cannot be used again.
 *
 * Time comes from the caller (the app's clock, `now()`), never from `time()`, so tests can set it.
 */
final class Totp
{
    public const DIGITS = 6;

    public const PERIOD = 30;

    /** Steps accepted either side of the current one (L238.1: one). */
    public const WINDOW = 1;

    /** Bytes of a new secret: 160 bits, the length RFC 4226 recommends; 32 Base32 characters. */
    public const SECRET_BYTES = 20;

    /** The HOTP value of $key at $counter (RFC 4226 section 5.3, dynamic truncation). */
    public static function hotp(#[\SensitiveParameter] string $key, int $counter, int $digits = self::DIGITS, string $algorithm = 'sha1'): string
    {
        $hash = hash_hmac($algorithm, pack('J', $counter), $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /** The time step a Unix timestamp falls in (RFC 6238 section 4.2, T0 = 0). */
    public static function step(int $timestamp, int $period = self::PERIOD): int
    {
        return intdiv($timestamp, $period);
    }

    /** The code of $key at a Unix timestamp. */
    public static function at(#[\SensitiveParameter] string $key, int $timestamp, int $digits = self::DIGITS, string $algorithm = 'sha1', int $period = self::PERIOD): string
    {
        return self::hotp($key, self::step($timestamp, $period), $digits, $algorithm);
    }

    /**
     * The step $code matches at $timestamp, within WINDOW steps either side, or null. A step at or
     * before $lastStep (the last one this account used) never matches: no code is accepted twice.
     * $code must already be the bare digits.
     */
    public static function verify(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $code, int $timestamp, ?int $lastStep = null): ?int
    {
        if (preg_match('/^\d{'.self::DIGITS.'}$/', $code) !== 1) {
            return null;
        }
        $current = self::step($timestamp);
        $matched = null;
        for ($step = $current - self::WINDOW; $step <= $current + self::WINDOW; $step++) {
            // Every step is computed and compared, so the time taken does not tell which one matched.
            if (hash_equals(self::hotp($key, $step), $code) && ($lastStep === null || $step > $lastStep) && $matched === null) {
                $matched = $step;
            }
        }

        return $matched;
    }

    /** A new random secret, as raw bytes (CSPRNG). */
    public static function newSecret(): string
    {
        return random_bytes(self::SECRET_BYTES);
    }

    /**
     * The otpauth URI an authenticator app reads from the QR code (Key Uri Format):
     * `otpauth://totp/{issuer}:{account}?secret=…&issuer=…&algorithm=SHA1&digits=6&period=30`.
     */
    public static function uri(string $issuer, string $account, #[\SensitiveParameter] string $base32Secret): string
    {
        $label = rawurlencode($issuer).':'.rawurlencode($account);

        return 'otpauth://totp/'.$label.'?'.http_build_query([
            'secret' => rtrim($base32Secret, '='),
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
