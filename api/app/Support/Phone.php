<?php

namespace App\Support;

/**
 * Phone numbers are stored in one shape so the per-conference uniqueness rule means something:
 * "+" and digits only. A leading 0 is read as a Ugandan number (0772123456 -> +256772123456).
 */
final class Phone
{
    public static function normalize(string $input, string $defaultCountryCode = '256'): ?string
    {
        $cleaned = preg_replace('/[\s().-]/', '', trim($input)) ?? '';
        if (! preg_match('/^\+?\d+$/', $cleaned)) {
            return null;
        }

        $normalized = match (true) {
            str_starts_with($cleaned, '+') => $cleaned,
            str_starts_with($cleaned, '00') => '+'.substr($cleaned, 2),
            str_starts_with($cleaned, '0') => '+'.$defaultCountryCode.substr($cleaned, 1),
            default => '+'.$cleaned,
        };

        return preg_match('/^\+\d{9,15}$/', $normalized) ? $normalized : null;
    }
}
