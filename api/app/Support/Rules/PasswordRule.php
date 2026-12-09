<?php

namespace App\Support\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** 8 to 72 bytes (bcrypt reads only 72), at least one letter and one number. */
final class PasswordRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $value = (string) $value;
        if (mb_strlen($value) < 8) {
            $fail('validation.cuc_password_short')->translate();
        } elseif (strlen($value) > 72) {
            $fail('validation.cuc_password_long')->translate();
        } elseif (! preg_match('/[A-Za-z]/', $value) || ! preg_match('/\d/', $value)) {
            $fail('validation.cuc_password_mix')->translate();
        }
    }
}
