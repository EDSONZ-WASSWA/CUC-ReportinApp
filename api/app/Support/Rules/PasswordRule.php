<?php

namespace App\Support\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * D79: a password being set (registration, IT admin, reset, change) is `auth.password_min_length`
 * (8) to `auth.password_max_length` (12) characters, with at least one letter and one number.
 * L240.4 (D46): it must also not be a known breached password, checked with Laravel's
 * `Password::uncompromised()` (only the first 5 characters of its SHA-1 leave the server; when the
 * service cannot be reached the password is accepted and the miss logged, BreachedPasswordVerifier).
 * Never applied at sign-in: passwords set before D79 keep working whatever their length. Passwords
 * the API generates are not checked.
 */
final class PasswordRule implements ValidationRule
{
    /** bcrypt reads only the first 72 bytes; a longer configured maximum must not pass that. */
    private const MAX_BYTES = 72;

    public static function minLength(): int
    {
        return max(1, (int) config('auth.password_min_length', 8));
    }

    public static function maxLength(): int
    {
        return max(self::minLength(), (int) config('auth.password_max_length', 12));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $value = (string) $value;
        $limits = ['min' => self::minLength(), 'max' => self::maxLength()];
        if (mb_strlen($value) < $limits['min']) {
            $fail('validation.cuc_password_short')->translate($limits);
        } elseif (mb_strlen($value) > $limits['max'] || strlen($value) > self::MAX_BYTES) {
            $fail('validation.cuc_password_long')->translate($limits);
        } elseif (! preg_match('/[A-Za-z]/', $value) || ! preg_match('/\d/', $value)) {
            $fail('validation.cuc_password_mix')->translate($limits);
        } elseif (self::breached($value)) {
            $fail('validation.cuc_password_breached')->translate();
        }
    }

    /** Laravel's breached-password rule, on its own, after the D79 checks passed. */
    private static function breached(#[\SensitiveParameter] string $value): bool
    {
        return Validator::make(['password' => $value], ['password' => [Password::min(1)->uncompromised()]])->fails();
    }
}
