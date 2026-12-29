<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountDeletionRequest;
use App\Models\Backup;
use App\Models\Currency;
use App\Models\Delegation;
use App\Models\Department;
use App\Models\EditRequest;
use App\Models\Form;
use App\Models\FormRequest;
use App\Models\FormVersion;
use App\Models\Intervention;
use App\Models\Period;
use App\Models\Posting;
use App\Models\SignInLock;
use App\Models\SupportIssue;
use App\Models\Target;
use App\Models\User;
use App\Services\BackupService;
use App\Services\Postings\PostingRules;
use App\Support\ConferenceClock;
use App\Support\ReportingStart;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * GET admin/overview — the figures behind the Administration landing cards.
 * Callable by any approved user; every block is computed and returned only when the
 * caller holds the matching permission, so a caller never sees what they cannot open.
 */
class AdminOverviewController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $out = ['attention' => []];

        // ---- Needs-your-attention items (each individually gated). L261.4: the pending approvals,
        // the returned reports and the duplicate pastor claims left; the queues below replace them. ----
        if ($user->can('backups.manage')) {
            $last = Backup::query()->whereNotNull('downloaded_at')->orderByDesc('downloaded_at')->value('downloaded_at');
            $out['attention']['backup_never_downloaded'] = $last === null;
            $out['attention']['backup_days_since_download'] = $last === null
                ? null
                : (int) floor(abs(now()->floatDiffInDays(Carbon::parse($last))));
        }
        $queues = self::queues($user);
        if ($queues !== []) {
            $out['queues'] = $queues;
        }

        // ---- Section cards ----
        if ($user->can('users.manage')) {
            $out['users'] = [
                'active' => User::query()->where('conference_id', $user->conference_id)->where('status', 'approved')->count(),
                'pending' => User::query()->where('conference_id', $user->conference_id)->where('status', 'pending')->count(),
            ];
        }
        if ($user->can('departments.manage') || $user->can('postings.manage') || $user->can('delegations.manage')) {
            $out['teams'] = [
                'departments' => Department::query()->count(),
                'active_delegations' => Delegation::query()
                    ->where('confirmation', Delegation::CONFIRMED)
                    ->whereNull('revoked_at')
                    ->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', ConferenceClock::today($user->conference_id)))
                    ->count(),
            ];
        }
        if ($user->can('currencies.manage') || $user->can('settings.manage') || $user->can('targets.manage')) {
            $out['reference'] = [
                'default_currency' => Currency::query()->where('is_default', true)->value('code'),
                'targets_year' => (int) ConferenceClock::now($user->conference_id)->year,
                'targets_set' => Target::query()->where('year', ConferenceClock::now($user->conference_id)->year)->exists(),
            ];
        }
        if ($user->can('announcements.send') || $user->can('reminders.send')) {
            $out['comms'] = ['next_reminder_on' => self::nextReminderOn()];
        }
        if ($user->can('forms.design')) {
            $out['forms'] = [
                'published' => Form::query()->readable()->count(),
                'draft_versions' => FormVersion::query()->whereNull('published_at')->count(),
            ];
        }
        if ($user->can('audit.view') || $user->can('settings.manage') || $user->can('data.purge') || $user->can('backups.manage')) {
            // Days since the newest successful backup: a failed run is no backup.
            $last = Backup::query()->where('status', Backup::SUCCEEDED)->selectRaw('max(coalesce(finished_at, created_at)) as at')->value('at');
            $out['system'] = [
                'last_backup_days' => $last === null ? null : (int) floor(abs(now()->floatDiffInDays(Carbon::parse($last)))),
                'storage_used_pct' => self::storageUsedPct(),
            ];
        }

        if ($out['attention'] === []) {
            unset($out['attention']);
        }

        return response()->json($out);
    }

    /**
     * L250.1: the work waiting for the caller, each count only with its permission, in the caller's
     * conference. No report content (L250.4).
     *
     * @return array<string, mixed>
     */
    private static function queues(User $user): array
    {
        $conferenceId = (int) $user->conference_id;
        $q = [];
        if ($user->can('users.approve')) {
            // The pastor claims GET /registrations lists (ApprovalService::pending), uncapped.
            $q['registrations'] = User::query()->where('conference_id', $conferenceId)->where('status', 'pending')
                ->whereHas('postings', fn ($p) => $p->where('status', 'pending')->where('post_type', Posting::TYPE_DISTRICT))
                ->count();
        }
        if ($user->can('edit_requests.decide')) {
            $q['edit_requests'] = EditRequest::query()->where('status', 'pending')->count();
        }
        if ($user->can('postings.manage')) {
            $q['postings_to_fix'] = count(PostingRules::toFix());
        }
        if ($user->can('forms.design')) {
            $q['form_requests'] = FormRequest::query()->whereNotIn('status', FormRequest::CLOSED)->count();
        }
        if ($user->can('interventions.request')) {
            $q['interventions'] = [
                'pending' => Intervention::query()->where('requested_by', $user->id)->where('status', 'pending')->count(),
                'live' => Intervention::query()->where('requested_by', $user->id)->where('status', 'approved')->where('expires_at', '>', now())->count(),
            ];
        }
        // L262.1: the system owners, who record the restore tests, see this queue too.
        if ($user->can('backups.manage') || $user->can('system.portal')) {
            $summary = BackupService::summary();
            $newest = Backup::query()->whereIn('status', [Backup::SUCCEEDED, Backup::FAILED])
                ->orderByRaw('coalesce(finished_at, created_at) desc')->orderByDesc('id')->value('status');
            $q['backups'] = ['failed' => $newest === Backup::FAILED, 'overdue' => (bool) $summary['overdue'], 'restore_test_due' => (bool) $summary['restore_test_due']];
        }
        if ($user->can('support.manage')) {
            $q['support_issues'] = SupportIssue::query()->whereIn('status', SupportIssue::UNRESOLVED)->count();
        }
        if ($user->can('users.manage')) {
            $q['locked_accounts'] = SignInLock::query()->where('locked_until', '>', now())
                ->whereIn('user_id', User::query()->where('conference_id', $conferenceId)->select('id'))
                ->distinct()->count('user_id');
            $q['deletion_requests'] = AccountDeletionRequest::query()->where('status', AccountDeletionRequest::PENDING)->count();
        }

        return $q;
    }

    /** Earliest upcoming due date across published forms' latest started periods. */
    private static function nextReminderOn(): ?string
    {
        $best = null;
        foreach (Form::query()->readable()->get() as $form) {
            $period = Period::query()
                ->where('cycle', $form->cycle)
                ->where('starts_on', '<=', ConferenceClock::today($form->conference_id))
                ->orderByDesc('year')->orderByDesc('number')
                ->first();
            // A retired form sends no reminder for a period it is closed for (L145), nor any form for
            // a period before reporting started (L215.2).
            if (! $period || ! $form->isOpenFor($period) || ! ReportingStart::expects($period)) {
                continue;
            }
            $due = $form->dueOn($period);
            if ($form->pastDue($period)) {
                continue;
            }
            if ($best === null || $due->lt($best)) {
                $best = $due;
            }
        }

        return $best?->toDateString();
    }

    /** Disk usage of the partition holding storage_path(); null when the host can't say. */
    private static function storageUsedPct(): ?int
    {
        try {
            $free = @disk_free_space(storage_path());
            $total = @disk_total_space(storage_path());
            if (! $free || ! $total) {
                return null;
            }

            return (int) round(($total - $free) / $total * 100);
        } catch (\Throwable) {
            return null;
        }
    }
}
