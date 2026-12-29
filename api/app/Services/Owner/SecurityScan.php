<?php

namespace App\Services\Owner;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\SecondStep;
use App\Services\Auth\Sessions;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `security:scan` (L271.2), hourly. Five rules read the audit log of every conference; each
 * threshold is a setting and 0 turns its rule off. A finding is stored once per rule, subject and
 * window (`dedupe_hash`). The rules only flag: they never lock an account.
 */
final class SecurityScan
{
    /**
     * Runs every rule. Returns the number of new findings.
     */
    public function run(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $settings = Settings::instance();
        $hour = $now->subHour();
        $hourKey = $now->utc()->format('Y-m-d\TH');
        $dayKey = $now->utc()->format('Y-m-d');
        $found = [];

        $threshold = (int) $settings->system('security.scan.account_failures');
        if ($threshold > 0) {
            $rows = AuditLog::query()->where('action', 'auth.login_failed')->whereNotNull('user_id')
                ->where('created_at', '>', $hour)->where('created_at', '<=', $now)
                ->groupBy('user_id')->havingRaw('count(*) >= ?', [$threshold])
                ->select('user_id', DB::raw('count(*) as n'), DB::raw('max(conference_id) as conference_id'))->get();
            foreach ($rows as $row) {
                $found[] = self::finding('account_failures', (int) $row->user_id, null, $row->conference_id, $hourKey, ['count' => (int) $row->n, 'hours' => 1]);
            }
        }

        $threshold = (int) $settings->system('security.scan.ip_accounts');
        if ($threshold > 0) {
            $byIp = [];
            AuditLog::query()->where('action', 'auth.login_failed')->whereNotNull('ip')
                ->where('created_at', '>', $hour)->where('created_at', '<=', $now)
                ->select(['id', 'ip', 'user_id', 'meta', 'conference_id'])->orderBy('id')
                ->chunk(1000, function ($entries) use (&$byIp) {
                    foreach ($entries as $entry) {
                        $hint = Sessions::ipHint((string) $entry->ip);
                        if ($hint === null) {
                            continue;
                        }
                        $who = $entry->user_id !== null ? 'u'.$entry->user_id : 'h'.(string) ($entry->meta['identifier_hash'] ?? '');
                        $byIp[$hint]['accounts'][$who] = true;
                        $byIp[$hint]['conference_id'] = $entry->conference_id;
                    }
                });
            foreach ($byIp as $hint => $data) {
                $n = count($data['accounts']);
                if ($n >= $threshold) {
                    $found[] = self::finding('ip_accounts', null, (string) $hint, $data['conference_id'], $hourKey, ['accounts' => $n, 'hours' => 1]);
                }
            }
        }

        $threshold = (int) $settings->system('security.scan.second_step_locks');
        if ($threshold > 0) {
            $rows = AuditLog::query()->where('action', 'auth.second_step.locked')->whereNotNull('user_id')
                ->where('created_at', '>', $hour)->where('created_at', '<=', $now)
                ->groupBy('user_id')->havingRaw('count(*) >= ?', [$threshold])
                ->select('user_id', DB::raw('count(*) as n'), DB::raw('max(conference_id) as conference_id'))->get();
            foreach ($rows as $row) {
                $found[] = self::finding('second_step_locks', (int) $row->user_id, null, $row->conference_id, $hourKey, ['count' => (int) $row->n, 'hours' => 1]);
            }
        }

        $threshold = (int) $settings->system('security.scan.privileged_new_devices');
        if ($threshold > 0) {
            $rows = AuditLog::query()->where('action', 'auth.new_device')->whereNotNull('user_id')
                ->where('created_at', '>', $hour)->where('created_at', '<=', $now)
                ->groupBy('user_id')->havingRaw('count(*) >= ?', [$threshold])
                ->select('user_id', DB::raw('count(*) as n'), DB::raw('max(conference_id) as conference_id'))->get();
            $users = User::withTrashed()->whereIn('id', $rows->pluck('user_id'))->get();
            $roles = SecondStep::roleNamesOf($users);
            foreach ($rows as $row) {
                if (array_intersect($roles[(int) $row->user_id] ?? [], Sessions::PRIVILEGED_ROLES) === []) {
                    continue;
                }
                $found[] = self::finding('privileged_new_devices', (int) $row->user_id, null, $row->conference_id, $hourKey, ['count' => (int) $row->n, 'hours' => 1]);
            }
        }

        $threshold = (int) $settings->system('security.scan.giving_churches');
        if ($threshold > 0) {
            $churches = [];
            AuditLog::query()->where('action', 'giving.view')->whereNotNull('user_id')
                ->where('created_at', '>', $now->subDay())->where('created_at', '<=', $now)
                ->select(['id', 'user_id', 'meta', 'conference_id'])->orderBy('id')
                ->chunk(1000, function ($entries) use (&$churches) {
                    foreach ($entries as $entry) {
                        $church = $entry->meta['church_id'] ?? null;
                        if ($church !== null) {
                            $churches[(int) $entry->user_id]['ids'][(string) $church] = true;
                            $churches[(int) $entry->user_id]['conference_id'] = $entry->conference_id;
                        }
                    }
                });
            foreach ($churches as $userId => $data) {
                $n = count($data['ids']);
                if ($n >= $threshold) {
                    $found[] = self::finding('giving_churches', $userId, null, $data['conference_id'], $dayKey, ['churches' => $n, 'hours' => 24]);
                }
            }
        }

        if ($found === []) {
            return 0;
        }
        $known = array_flip(User::withTrashed()->whereIn('id', array_filter(array_column($found, 'user_id')))->pluck('id')->all());
        $inserted = 0;
        foreach ($found as $row) {
            if ($row['user_id'] !== null && ! isset($known[$row['user_id']])) {
                $row['user_id'] = null;
            }
            $inserted += DB::table('security_findings')->insertOrIgnore($row + ['created_at' => now(), 'updated_at' => now()]);
        }

        return $inserted;
    }

    /** @return array<string, mixed> */
    private static function finding(string $rule, ?int $userId, ?string $ipHint, mixed $conferenceId, string $window, array $details): array
    {
        return [
            'conference_id' => $conferenceId === null ? null : (int) $conferenceId,
            'rule' => $rule,
            'user_id' => $userId,
            'ip_hint' => $ipHint,
            'window_key' => $window,
            'dedupe_hash' => hash('sha256', implode('|', [$rule, (string) $userId, (string) $ipHint, $window])),
            'found_at' => CarbonImmutable::now(),
            'details' => json_encode($details),
        ];
    }
}
