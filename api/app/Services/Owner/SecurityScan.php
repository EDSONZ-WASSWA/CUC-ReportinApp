<?php

namespace App\Services\Owner;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SystemAlertNotification;
use App\Services\Auth\SecondStep;
use App\Services\Auth\Sessions;
use App\Services\OwnerAlerts;
use App\Support\Owner\PortalUrl;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `security:scan` (L271.2), hourly. Six rules read the audit log of every conference; each
 * threshold is a setting and 0 turns its rule off. A finding is stored once per rule, subject and
 * window (`dedupe_hash`). The rules only flag: they never lock an account.
 * L283.3: the sixth, `reset_pair`, is one person changing an account's email or password and also
 * resetting its second step within a few hours (how an account is taken over); each new one is
 * told to the system owners (`security_reset_pair`).
 * L340.1: `giving_churches` counts every read of giving by name, whichever way its entry names the church.
 */
final class SecurityScan
{
    /**
     * The reads of members' giving by name the `giving_churches` rule counts (L340.1): the audit
     * log's `giving_views` category (AuditCategories), a report's giving and the givers list.
     */
    public const GIVING_ACTIONS = ['giving.view', 'givers.view'];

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
            AuditLog::query()->whereIn('action', self::GIVING_ACTIONS)->whereNotNull('user_id')
                ->where('created_at', '>', $now->subDay())->where('created_at', '<=', $now)
                ->select(['id', 'user_id', 'subject_type', 'subject_id', 'meta', 'conference_id'])->orderBy('id')
                ->chunk(1000, function ($entries) use (&$churches) {
                    foreach ($entries as $entry) {
                        $church = self::churchOf($entry);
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

        $hours = (int) $settings->system('security.scan.reset_pair_hours');
        if ($hours > 0) {
            array_push($found, ...self::resetPairs($now, $hours));
        }

        if ($found === []) {
            return 0;
        }
        // A finding names only accounts and conferences that exist (L283.14).
        $known = array_flip(User::withTrashed()->whereIn('id', array_filter(array_column($found, 'user_id')))->pluck('id')->all());
        $conferences = array_flip(DB::table('conferences')->whereIn('id', array_filter(array_column($found, 'conference_id')))->pluck('id')->all());
        $inserted = 0;
        foreach ($found as $row) {
            if ($row['user_id'] !== null && ! isset($known[$row['user_id']])) {
                $row['user_id'] = null;
            }
            if ($row['conference_id'] !== null && ! isset($conferences[$row['conference_id']])) {
                $row['conference_id'] = null;
            }
            $new = DB::table('security_findings')->insertOrIgnore($row + ['created_at' => now(), 'updated_at' => now()]);
            $inserted += $new;
            if ($new > 0 && $row['rule'] === 'reset_pair') {
                self::alertResetPair($row);
            }
        }

        return $inserted;
    }

    /**
     * L283.3: every second-step reset of the last `$hours` (and one more, so an hourly run never
     * misses one) whose maker also changed the account's email or reset its password within
     * `$hours` of it, before or after. The maker is an account (`user_id`) or the console's operator.
     *
     * @return list<array<string, mixed>>
     */
    private static function resetPairs(CarbonImmutable $now, int $hours): array
    {
        $since = $now->subHours($hours + 1);
        $resets = AuditLog::query()->where('action', 'auth.second_step.reset')->where('subject_type', 'user')
            ->whereNotNull('subject_id')->where('created_at', '>', $since)->where('created_at', '<=', $now)
            ->orderBy('id')->limit(2000)->get(['id', 'user_id', 'subject_id', 'meta', 'conference_id', 'created_at']);
        if ($resets->isEmpty()) {
            return [];
        }
        $changes = AuditLog::query()->whereIn('action', ['user.update', 'user.reset_password'])->where('subject_type', 'user')
            ->whereIn('subject_id', $resets->pluck('subject_id')->unique()->values())
            ->where('created_at', '>', $since->subHours($hours))->where('created_at', '<=', $now)
            ->orderBy('id')->get(['id', 'action', 'user_id', 'subject_id', 'meta', 'created_at'])
            ->filter(fn (AuditLog $c) => $c->action === 'user.reset_password' || in_array('email', (array) ($c->meta['changed'] ?? []), true))
            ->groupBy(fn (AuditLog $c) => (int) $c->subject_id);
        $found = [];
        foreach ($resets as $reset) {
            $actor = self::actorOf($reset);
            if ($actor === null || $actor === 'u'.$reset->subject_id) {
                continue;
            }
            $pair = ($changes->get((int) $reset->subject_id) ?? collect())->first(fn (AuditLog $c) => self::actorOf($c) === $actor
                && abs($c->created_at->getTimestamp() - $reset->created_at->getTimestamp()) <= $hours * 3600);
            if ($pair === null) {
                continue;
            }
            $found[] = self::finding('reset_pair', (int) $reset->subject_id, null, $reset->conference_id, 'a'.$reset->id, [
                'actor_id' => $reset->user_id !== null ? (int) $reset->user_id : null, 'via' => self::viaOf($reset), 'hours' => $hours,
            ]);
        }

        return $found;
    }

    /**
     * L340.1: the church a giving read is of. A report's read names it in `meta.church_id`; phase
     * 11's register, rights export and givers list name it as the entry's subject.
     */
    private static function churchOf(AuditLog $entry): ?string
    {
        $church = $entry->meta['church_id'] ?? null;
        if ($church === null && $entry->subject_type === 'church') {
            $church = $entry->subject_id;
        }

        return $church === null || $church === '' ? null : (string) (int) $church;
    }

    /** Who made an entry: `u<id>` for an account, `c<operator>` at the console, null when unknown. */
    private static function actorOf(AuditLog $entry): ?string
    {
        if ($entry->user_id !== null) {
            return 'u'.(int) $entry->user_id;
        }
        $operator = (string) ($entry->meta['operator'] ?? '');

        return ($entry->meta['via'] ?? null) === 'console' && $operator !== '' ? 'c'.$operator : null;
    }

    private static function viaOf(AuditLog $entry): string
    {
        return match ($entry->meta['via'] ?? null) {
            'console' => 'console',
            'portal' => 'portal',
            default => 'app',
        };
    }

    /**
     * The owner alert for a new `reset_pair` finding: to OWNER_ALERT_EMAILS, else the system owners
     * but the one who made the changes, never the IT admins. Ids and hours only.
     *
     * @param  array<string, mixed>  $row
     */
    private static function alertResetPair(array $row): void
    {
        $details = json_decode((string) $row['details'], true) ?: [];
        $actor = isset($details['actor_id']) ? (int) $details['actor_id'] : null;
        $who = $actor !== null ? __('cuc.mail.security_reset_pair.person', ['id' => (string) $actor])
            : __('cuc.mail.security_reset_pair.console');
        OwnerAlerts::send(new SystemAlertNotification('security_reset_pair', [
            'who' => $who, 'account' => (string) ($row['user_id'] ?? '-'), 'hours' => (string) ($details['hours'] ?? ''),
        ], PortalUrl::to('/security')), null, $actor !== null ? [$actor] : []);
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
