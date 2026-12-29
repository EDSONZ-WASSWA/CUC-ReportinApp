<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditReader;
use App\Services\Auth\SecondStep;
use App\Support\Access;
use App\Support\ConferenceClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The security page (L251, `audit.view`): sign-in counts and two warnings for unusual activity,
 * the sign-in events in the audit log's shape, and a read-only view of the roles. Scoped like the
 * audit log (AuditReader::scope). No report content: these are sign-in entries only.
 */
class SecurityAdminController extends Controller
{
    /** Event type => the audit actions it covers. */
    public const TYPES = [
        'failed_sign_in' => ['auth.login_failed'],
        'lockout' => ['auth.lockout', 'auth.second_step.locked'],
        'new_device' => ['auth.new_device'],
        'second_step_failed' => ['auth.second_step.failed'],
    ];

    /** L251.2: this many failed sign-ins from one address within an hour is a warning. */
    public const ADDRESS_FAILURES = 20;

    /** L251.2: more than this many new devices for one account in a day is a warning. */
    public const NEW_DEVICES_PER_DAY = 3;

    /** At most this many address warnings, the most failures first. */
    public const MAX_ADDRESS_WARNINGS = 50;

    public function summary(Request $request): JsonResponse
    {
        $input = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'conference_id' => ['nullable', 'integer'],
        ]);
        $conferenceId = AuditReader::scope($request->user(), $input);
        $since = now()->subDays((int) ($input['days'] ?? 7));
        $window = fn () => AuditLog::query()->where('created_at', '>=', $since)
            ->when($conferenceId !== null, fn (Builder $q) => $q->where('conference_id', $conferenceId));

        $byAction = $window()->whereIn('action', array_merge(...array_values(self::TYPES)))
            ->groupBy('action')->selectRaw('action, count(*) as n')->pluck('n', 'action');
        $count = fn (string $type) => (int) collect(self::TYPES[$type])->sum(fn (string $a) => (int) ($byAction[$a] ?? 0));

        return response()->json([
            'counts' => [
                'failed_sign_ins' => $count('failed_sign_in'),
                'lockouts' => $count('lockout'),
                'new_devices' => $count('new_device'),
                'second_step_failures' => $count('second_step_failed'),
            ],
            'warnings' => [
                ...self::addressWarnings($window),
                ...self::deviceWarnings($window, $conferenceId ?? $request->user()->conference_id),
            ],
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $input = $request->validate([
            'type' => ['nullable', 'string', Rule::in(array_keys(self::TYPES))],
            'user_id' => ['nullable', 'integer'],
            'ip' => ['nullable', 'string', 'max:45'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'conference_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $conferenceId = AuditReader::scope($request->user(), $input);
        $zoneOf = $conferenceId ?? $request->user()->conference_id;
        $actions = filled($input['type'] ?? null) ? self::TYPES[$input['type']] : array_merge(...array_values(self::TYPES));
        $page = AuditLog::query()->whereIn('action', $actions)
            ->when($conferenceId !== null, fn (Builder $q) => $q->where('conference_id', $conferenceId))
            ->when(isset($input['user_id']), fn (Builder $q) => $q->where('user_id', (int) $input['user_id']))
            ->when(filled($input['ip'] ?? null), fn (Builder $q) => $q->where('ip', (string) $input['ip']))
            ->when(filled($input['from'] ?? null), fn (Builder $q) => $q->where('created_at', '>=',
                ConferenceClock::parse((string) $input['from'], $zoneOf)->startOfDay()->utc()))
            ->when(filled($input['to'] ?? null), fn (Builder $q) => $q->where('created_at', '<',
                ConferenceClock::parse((string) $input['to'], $zoneOf)->startOfDay()->addDay()->utc()))
            ->orderByDesc('id')
            ->with('user:id,name')
            ->paginate((int) ($input['per_page'] ?? 50));

        return response()->json([
            'data' => AuditReader::rows($request->user(), $page->getCollection()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** L251.4: what each role may do, from Access (the code's grant table), read-only. */
    public function roles(Request $request): JsonResponse
    {
        $grants = Access::grants();
        $required = [...SecondStep::requiredRoles(), ...SecondStep::extraRoles($request->user()->conference_id)];

        return response()->json(['roles' => collect(Access::ROLES)->map(function (string $label, string $role) use ($grants, $required) {
            $permissions = $grants[$role] ?? [];
            sort($permissions);

            return [
                'role' => $role,
                'label' => $label,
                'permissions' => array_values(array_unique($permissions)),
                'second_step_required' => in_array($role, $required, true),
            ];
        })->values()]);
    }

    /**
     * One warning per address with 20 or more failed sign-ins within an hour: its busiest hour.
     *
     * @param  callable(): Builder  $window
     * @return list<array{kind: string, ip: string, count: int, from: string, to: string}>
     */
    private static function addressWarnings(callable $window): array
    {
        $ips = $window()->where('action', 'auth.login_failed')->whereNotNull('ip')
            ->groupBy('ip')->havingRaw('count(*) >= ?', [self::ADDRESS_FAILURES])->pluck('ip');
        $warnings = [];
        foreach ($ips as $ip) {
            $times = $window()->where('action', 'auth.login_failed')->where('ip', $ip)->orderBy('created_at')->orderBy('id')
                ->pluck('created_at')->map(fn ($t) => CarbonImmutable::parse($t))->values();
            $best = null;
            for ($start = 0, $end = 0, $n = $times->count(); $end < $n; $end++) {
                while ($times[$start]->lt($times[$end]->subHour())) {
                    $start++;
                }
                $size = $end - $start + 1;
                if ($best === null || $size > $best[0]) {
                    $best = [$size, $start, $end];
                }
            }
            if ($best !== null && $best[0] >= self::ADDRESS_FAILURES) {
                $warnings[] = [
                    'kind' => 'address_failures', 'ip' => (string) $ip, 'count' => $best[0],
                    'from' => $times[$best[1]]->toIso8601String(), 'to' => $times[$best[2]]->toIso8601String(),
                ];
            }
        }
        usort($warnings, fn (array $a, array $b) => [$b['count'], $b['to']] <=> [$a['count'], $a['to']]);

        return array_slice($warnings, 0, self::MAX_ADDRESS_WARNINGS);
    }

    /**
     * One warning per account and conference day with more than 3 new devices.
     *
     * @param  callable(): Builder  $window
     * @return list<array{kind: string, user: ?array{id: int, name: string}, count: int, day: string}>
     */
    private static function deviceWarnings(callable $window, ?int $conferenceId): array
    {
        $tz = ConferenceClock::timezone($conferenceId);
        $perDay = [];
        foreach ($window()->where('action', 'auth.new_device')->whereNotNull('user_id')->get(['user_id', 'created_at']) as $entry) {
            $day = CarbonImmutable::parse($entry->created_at)->setTimezone($tz)->toDateString();
            $key = $entry->user_id.'|'.$day;
            $perDay[$key] = ($perDay[$key] ?? 0) + 1;
        }
        $over = array_filter($perDay, fn (int $n) => $n > self::NEW_DEVICES_PER_DAY);
        $names = User::query()->whereIn('id', array_map(fn (string $k) => (int) explode('|', $k)[0], array_keys($over)))->pluck('name', 'id');
        $warnings = [];
        foreach ($over as $key => $n) {
            [$userId, $day] = explode('|', $key);
            $name = $names[(int) $userId] ?? null;
            $warnings[] = ['kind' => 'new_devices', 'user' => $name === null ? null : ['id' => (int) $userId, 'name' => (string) $name], 'count' => $n, 'day' => $day];
        }
        usort($warnings, fn (array $a, array $b) => [$b['day'], $b['count']] <=> [$a['day'], $a['count']]);

        return $warnings;
    }
}
