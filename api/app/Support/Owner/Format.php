<?php

namespace App\Support\Owner;

use App\Support\Access;
use App\Support\ConferenceClock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Lang;
use Throwable;

/** How the portal writes times, sizes and missing values. Times in the conference's zone (D82). */
final class Format
{
    public static function time(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        try {
            $at = $value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : CarbonImmutable::parse((string) $value);

            return $at->setTimezone(ConferenceClock::timezone())->format('Y-m-d H:i');
        } catch (Throwable) {
            return '—';
        }
    }

    public static function bytes(?int $bytes): string
    {
        if ($bytes === null) {
            return __('owner.not_available');
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) (int) $value : number_format($value, 1)).' '.$units[$i];
    }

    /** L283.16: a role by its label, as the app shows it (Access::ROLES). */
    public static function role(string $role): string
    {
        return Access::ROLES[$role] ?? $role;
    }

    /** @param  iterable<string>  $roles */
    public static function roles(iterable $roles): string
    {
        $labels = [];
        foreach ($roles as $role) {
            $labels[] = self::role((string) $role);
        }

        return $labels === [] ? '—' : implode(', ', $labels);
    }

    /** L283.16: an account's status by its label. */
    public static function status(?string $status): string
    {
        $key = 'owner.account_status.'.(string) $status;

        return $status === null || $status === '' ? '—' : (Lang::has($key) ? (string) __($key) : $status);
    }

    public static function value(mixed $value): string
    {
        return $value === null || $value === '' ? __('owner.not_available') : (string) $value;
    }

    /** Hours since a time, whole. */
    public static function hoursSince(mixed $value): ?int
    {
        try {
            $at = $value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : CarbonImmutable::parse((string) $value);

            return (int) floor($at->diffInMinutes(CarbonImmutable::now(), true) / 60);
        } catch (Throwable) {
            return null;
        }
    }

    /** A JSON value for a `<pre>`, pretty, never more than 8000 characters. */
    public static function json(mixed $value): string
    {
        return mb_substr((string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 0, 8000);
    }
}
