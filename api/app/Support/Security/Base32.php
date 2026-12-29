<?php

namespace App\Support\Security;

use InvalidArgumentException;

/**
 * Base32 of RFC 4648 section 6 (alphabet A–Z 2–7, `=` padding), written here so the second step
 * needs no library (L238.1). Authenticator apps read the TOTP secret in this form.
 */
final class Base32
{
    public const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Encodes bytes; with $pad false the trailing `=` are left out (the otpauth URI's form). */
    public static function encode(string $bytes, bool $pad = true): string
    {
        if ($bytes === '') {
            return '';
        }
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $group) {
            $out .= self::ALPHABET[bindec(str_pad($group, 5, '0', STR_PAD_RIGHT))];
        }

        return $pad ? str_pad($out, (int) (ceil(strlen($out) / 8) * 8), '=', STR_PAD_RIGHT) : $out;
    }

    /**
     * Decodes Base32, case-insensitively, with or without padding. Throws on any other character, on
     * a length no encoder makes, or on non-zero bits left over at the end (RFC 4648 section 3.5).
     */
    public static function decode(string $text): string
    {
        $text = rtrim(strtoupper($text), '=');
        if ($text === '') {
            return '';
        }
        if (! in_array(strlen($text) % 8, [0, 2, 4, 5, 7], true)) {
            throw new InvalidArgumentException('Not a Base32 length.');
        }
        $bits = '';
        foreach (str_split($text) as $char) {
            $value = strpos(self::ALPHABET, $char);
            if ($value === false) {
                throw new InvalidArgumentException('Not a Base32 character.');
            }
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }
        $whole = intdiv(strlen($bits), 8) * 8;
        if (trim(substr($bits, $whole), '0') !== '') {
            throw new InvalidArgumentException('Base32 padding bits are not zero.');
        }
        $out = '';
        foreach (str_split(substr($bits, 0, $whole), 8) as $byte) {
            $out .= chr(bindec($byte));
        }

        return $out;
    }
}
