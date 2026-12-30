<?php

namespace App\Services\Auth;

use App\Models\SignInDevice;
use App\Models\User;
use App\Notifications\SecurityNotification;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Support\Access;
use App\Support\ConferenceClock;
use App\Support\Observability\AppClient;
use App\Support\Security\UserAgentLabel;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sessions and devices (D46, L239). Every token is one session; its class, set at sign-in from the
 * client and the account's roles, decides its limits:
 * - web, `privileged` (system owners, IT admins, the three officers): `session.web_idle_minutes_privileged` idle;
 * - web, `other`: `session.web_idle_minutes_other` idle;
 * - both web classes end `session.web_max_hours` after sign-in;
 * - `native` (ios, android): `session.phone_idle_days` idle since the app lock exists (L279.5; none
 *   before it, L256.2), `session.native_days` in all.
 * A token from before phase 9 (no class) is a web session of the strictest class (L256.1).
 */
final class Sessions
{
    public const CLIENTS = ['web', 'ios', 'android'];

    public const PRIVILEGED = 'privileged';

    public const OTHER = 'other';

    public const NATIVE = 'native';

    /** Web sessions of these roles get the shorter idle limit (L239.2). */
    public const PRIVILEGED_ROLES = [Access::SYSTEM_OWNER, Access::IT_ADMIN, ...Access::OFFICERS];

    /** The class of a new session (L239.2). */
    public static function classFor(User $user, string $client): string
    {
        if ($client !== 'web') {
            return self::NATIVE;
        }

        return array_intersect(SecondStep::roleNames($user), self::PRIVILEGED_ROLES) !== [] ? self::PRIVILEGED : self::OTHER;
    }

    /** A token's class; one without (made before phase 9, or not through sign-in) is the strictest web class. */
    public static function classOf(PersonalAccessToken $token): string
    {
        $class = $token->getAttribute('session_class');

        return in_array($class, [self::PRIVILEGED, self::OTHER, self::NATIVE], true) ? $class : self::PRIVILEGED;
    }

    public static function clientOf(PersonalAccessToken $token): string
    {
        $client = $token->getAttribute('client');

        return in_array($client, self::CLIENTS, true) ? $client : 'web';
    }

    /** Minutes without use after which the session ends. Read on every request. */
    public static function idleMinutes(string $class, ?int $conferenceId): ?int
    {
        return match ($class) {
            // L279.5: the app lock guards an unattended phone; the session ends after days unused.
            self::NATIVE => self::setting('session.phone_idle_days', $conferenceId) * 1440,
            self::OTHER => self::setting('session.web_idle_minutes_other', $conferenceId),
            default => self::setting('session.web_idle_minutes_privileged', $conferenceId),
        };
    }

    /** When a session of $class begun at $from ends in any case. */
    public static function absoluteEnd(string $class, ?int $conferenceId, CarbonInterface $from): CarbonImmutable
    {
        $from = CarbonImmutable::instance($from);

        return $class === self::NATIVE
            ? $from->addDays(self::setting('session.native_days', $conferenceId))
            : $from->addHours(self::setting('session.web_max_hours', $conferenceId));
    }

    /** A token's absolute end: its `expires_at`, or for a token from before phase 9 its creation plus the limit. */
    public static function endOf(PersonalAccessToken $token): ?CarbonImmutable
    {
        if ($token->expires_at !== null) {
            return CarbonImmutable::instance($token->expires_at);
        }

        return $token->created_at === null ? null
            : self::absoluteEnd(self::classOf($token), $token->tokenable?->conference_id, $token->created_at);
    }

    private static function setting(string $key, ?int $conferenceId): int
    {
        $value = $conferenceId === null ? Settings::defaultOf($key) : Settings::instance()->get($key, $conferenceId);

        return max(1, (int) $value);
    }

    /** What the device list shows: "Chrome on Windows" on the web, the device name on a phone (L256.3). */
    public static function label(string $client, ?string $deviceName, ?string $userAgent): string
    {
        if ($client === 'web') {
            return UserAgentLabel::of($userAgent);
        }
        $name = trim((string) $deviceName);

        return mb_substr($name !== '' ? $name : ($client === 'ios' ? 'iPhone or iPad' : 'Android phone'), 0, 100);
    }

    /** The address shortened (L256.3): `41.210.x.x`; IPv6, its first four groups. */
    public static function ipHint(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);

            return "{$parts[0]}.{$parts[1]}.x.x";
        }
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return null;
        }
        $groups = array_map(fn (string $g) => ltrim($g, '0') ?: '0', str_split(bin2hex($packed), 4));

        return implode(':', array_slice($groups, 0, 4)).':x:x:x:x';
    }

    /**
     * Issues the session's token once the sign-in is complete (the password alone, or after the
     * second step), with its class, absolute end and device. Audits `auth.login` and, from a device
     * the account has not used before, `auth.new_device` with the user told (L239.4).
     *
     * @return array{token: string, session: PersonalAccessToken, new_device: bool}
     */
    public static function issue(User $user, string $client, ?string $deviceIdHash, ?string $deviceName, string $method, Request $request): array
    {
        $now = CarbonImmutable::now();
        $class = self::classFor($user, $client);
        $label = self::label($client, $deviceName, $request->userAgent());
        $newDevice = self::isNewDevice($user, $deviceIdHash);
        $temporary = (bool) $user->must_change_password;

        $issued = $user->createToken(mb_substr(trim((string) $deviceName) ?: $client, 0, 100), ['*'], self::absoluteEnd($class, $user->conference_id, $now));
        $session = $issued->accessToken;
        // L270.5: the app version the session signed in with (`X-App-Version`), kept current by RequestLog.
        $version = AppClient::version($request);
        $session->forceFill([
            'client' => $client, 'session_class' => $class, 'device_id_hash' => $deviceIdHash,
            'label' => $label, 'ip_hint' => self::ipHint($request->ip()),
            'app_version' => $version['version'], 'app_build' => $version['build'],
        ])->save();
        self::rememberDevice($user, $deviceIdHash, $client, $label, $now);
        $user->forceFill(['last_login_at' => $now])->save();

        AuditLogger::record('auth.login', $user->conference_id, $user->id, 'user', $user->id, array_filter([
            'method' => $method, 'client' => $client, 'temporary_password' => $temporary ?: null, 'new_device' => $newDevice,
            'session_id' => $session->id,
        ], fn ($v) => $v !== null));
        if ($newDevice) {
            self::tellNewDevice($user, $session, $client, $label, $now);
        }

        return ['token' => $issued->plainTextToken, 'session' => $session, 'new_device' => $newDevice];
    }

    /**
     * New when the device id is one the account has not used, or none was sent (L256.1); never on
     * the account's very first sign-in.
     */
    private static function isNewDevice(User $user, ?string $deviceIdHash): bool
    {
        $known = SignInDevice::query()->where('user_id', $user->id);
        if ($user->last_login_at === null && ! $known->exists()) {
            return false;
        }

        return $deviceIdHash === null || ! (clone $known)->where('device_id_hash', $deviceIdHash)->exists();
    }

    private static function rememberDevice(User $user, ?string $deviceIdHash, string $client, string $label, CarbonImmutable $now): void
    {
        if ($deviceIdHash === null) {
            return;
        }
        $device = SignInDevice::query()->firstOrNew(['user_id' => $user->id, 'device_id_hash' => $deviceIdHash]);
        $device->forceFill([
            'conference_id' => $user->conference_id, 'client' => $client, 'label' => $label,
            'first_seen_at' => $device->first_seen_at ?? $now, 'last_seen_at' => $now,
        ])->save();
    }

    private static function tellNewDevice(User $user, PersonalAccessToken $session, string $client, string $label, CarbonImmutable $now): void
    {
        AuditLogger::record('auth.new_device', $user->conference_id, $user->id, 'user', $user->id, ['client' => $client, 'label' => $label]);
        $timezone = ConferenceClock::timezone($user->conference_id);
        $replace = [
            'client' => __("cuc.security.client.{$client}"), 'label' => $label,
            'at' => $now->setTimezone($timezone)->format('j M Y, H:i'), 'timezone' => $timezone,
        ];
        NotificationService::notify([$user], $user->conference_id, 'security_new_device', $replace, ['session_id' => $session->id]);
        if (filled($user->email)) {
            $user->notify(new SecurityNotification('security_new_device', $replace));
        }
    }

    /**
     * One session as the device lists show it.
     *
     * @return array<string, mixed>
     */
    public static function describe(PersonalAccessToken $token, ?int $currentId = null): array
    {
        return [
            'id' => $token->id,
            'client' => self::clientOf($token),
            'label' => $token->getAttribute('label') ?? (self::clientOf($token) === 'web' ? 'Browser' : $token->name),
            'ip_hint' => $token->getAttribute('ip_hint'),
            'created_at' => $token->created_at?->toIso8601String(),
            'last_used_at' => ($token->last_used_at ?? $token->created_at)?->toIso8601String(),
            'expires_at' => self::endOf($token)?->toIso8601String(),
            'current' => $currentId !== null && $token->id === $currentId,
        ];
    }

    /**
     * The current token as `/me` shows it.
     *
     * @return array{id: int, client: string, class: string, idle_minutes: ?int, expires_at: ?string}|null
     */
    public static function current(?PersonalAccessToken $token, User $user): ?array
    {
        if ($token === null) {
            return null;
        }
        $class = self::classOf($token);

        return [
            'id' => $token->id,
            'client' => self::clientOf($token),
            'class' => $class,
            'idle_minutes' => self::idleMinutes($class, $user->conference_id),
            'expires_at' => self::endOf($token)?->toIso8601String(),
        ];
    }

    /**
     * The account's live sessions, last used first.
     *
     * @return Collection<int, PersonalAccessToken>
     */
    public static function live(User $user)
    {
        $now = CarbonImmutable::now();

        return $user->tokens()->get()
            ->filter(function (PersonalAccessToken $t) use ($now, $user) {
                $t->setRelation('tokenable', $user);
                $end = self::endOf($t);
                $idle = self::idleMinutes(self::classOf($t), $user->conference_id);
                $lastUsed = $t->last_used_at ?? $t->created_at;

                return ($end === null || $end->isAfter($now)) && ($idle === null || $lastUsed === null || $lastUsed->gte($now->subMinutes($idle)));
            })
            ->sortByDesc(fn (PersonalAccessToken $t) => ($t->last_used_at ?? $t->created_at)?->getTimestamp() ?? 0)
            ->values();
    }
}
