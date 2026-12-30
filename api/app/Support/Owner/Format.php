<?php

namespace App\Support\Owner;

use App\Services\Translations\Terms;
use App\Support\Access;
use App\Support\ConferenceClock;
use App\Support\Settings\Settings;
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

    /**
     * L283.16, L285.2: a role by the organisation's name for it, as the app shows it: the term
     * `role.<name>` (Terms, English) of the account's conference, or of the home conference for a
     * system owner; Access::ROLES when there is no conference or no term.
     */
    public static function role(string $role, ?int $conferenceId = null): string
    {
        $term = self::term("role.{$role}", $conferenceId);

        return $term ?? Access::ROLES[$role] ?? $role;
    }

    /** @param  iterable<string>  $roles */
    public static function roles(iterable $roles, ?int $conferenceId = null): string
    {
        $labels = [];
        foreach ($roles as $role) {
            $labels[] = self::role((string) $role, $conferenceId);
        }

        return $labels === [] ? '—' : implode(', ', $labels);
    }

    /**
     * L285.2: a posting's position as the app writes it: a position that is also a role (district
     * pastor, associate pastor, zone leader, church treasurer) by its role term, the others by the
     * portal's labels (the app's `accounts.position.*`).
     */
    public static function position(?string $position, ?int $conferenceId = null): string
    {
        if ($position === null || $position === '') {
            return '—';
        }
        if (isset(Access::ROLES[$position])) {
            return self::role($position, $conferenceId);
        }
        $key = 'owner.positions.'.$position;

        return Lang::has($key) ? (string) __($key) : $position;
    }

    /** L285.2: a posting's kind: the level's term (zone, district, church), or "Department or office". */
    public static function postType(?string $type, ?int $conferenceId = null): string
    {
        if ($type === null || $type === '') {
            return '—';
        }
        $term = isset(Terms::LEVELS[$type]) ? self::term("level.{$type}.one", $conferenceId) : null;
        $key = 'owner.post_types.'.$type;

        return $term ?? (Lang::has($key) ? (string) __($key) : (Terms::LEVELS[$type][0] ?? $type));
    }

    /** L285.2: a posting's status by its label. */
    public static function postingStatus(?string $status): string
    {
        $key = 'owner.posting_status.'.(string) $status;

        return $status === null || $status === '' ? '—' : (Lang::has($key) ? (string) __($key) : $status);
    }

    /** A term of the conference (the home conference when none), English; null when there is none. */
    private static function term(string $key, ?int $conferenceId): ?string
    {
        $conferenceId ??= Settings::instance()->homeConferenceId();
        if ($conferenceId === null) {
            return null;
        }
        try {
            $value = Terms::get($conferenceId, $key, 'en');
        } catch (Throwable) {
            return null;
        }

        return $value !== '' && $value !== $key ? $value : null;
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
