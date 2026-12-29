<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Models\AuditLog;
use App\Models\Form;
use App\Models\Intervention;
use App\Models\Submission;
use App\Models\User;
use App\Services\Export\PaperData;
use App\Services\Translations\FormLabels;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * D62, D69: the IT admin (or a system owner) may look at one report only after a recipient of its
 * form approves, read-only and for a limited time. Every step is audited (request, approve,
 * refuse, revoke, withdraw, view, expire), with no answers in any entry; member names in giving
 * sections are masked. An intervention never marks a report received (D75).
 */
final class InterventionService
{
    public const STATUSES = ['pending', 'approved', 'refused', 'revoked', 'withdrawn', 'expired'];

    public static function request(User $user, Submission $submission, string $reason): Intervention
    {
        if (! $user->hasPermissionTo('interventions.request')) {
            throw AppException::forbidden();
        }
        // L265.5: a draft is the reporter's own work in progress, not a report anyone received.
        if ($submission->status === 'draft') {
            throw AppException::invalid('report_not_sent', 'submission_id');
        }
        $open = Intervention::query()->where('submission_id', $submission->id)->where('requested_by', $user->id)
            ->where(fn ($q) => $q->where('status', 'pending')
                ->orWhere(fn ($q) => $q->where('status', 'approved')->where('expires_at', '>', now())))
            ->exists();
        if ($open) {
            throw AppException::conflict('intervention_pending');
        }
        $intervention = Intervention::query()->create([
            'conference_id' => $submission->conference_id, 'submission_id' => $submission->id,
            'requested_by' => $user->id,
            'requester_kind' => $user->hasRole(Access::SYSTEM_OWNER) ? 'system_owner' : 'it_admin',
            'reason' => $reason, 'status' => 'pending',
        ]);
        AuditLogger::record('intervention.request', $submission->conference_id, $user->id, 'intervention', $intervention->id, [
            'submission_id' => $submission->id, 'reference_no' => $submission->reference_no,
        ]);
        // G9: the notice opens the decision, so it names the request only (no `submission_id`).
        NotificationService::notify(RecipientResolver::recipientUsers($submission->form), $submission->conference_id, 'intervention_requested',
            ['name' => $user->name, 'reference' => (string) $submission->reference_no, 'form' => $submission->form->displayName(),
                'subject' => SubmissionService::subjectName($submission), 'reason' => $reason],
            ['intervention_id' => $intervention->id]);

        return $intervention;
    }

    /** May decide: holds `interventions.decide`, receives the report's form, and did not ask. */
    public static function canDecide(User $user, Intervention $intervention): bool
    {
        $form = $intervention->submission?->form;

        return $form !== null && $user->hasPermissionTo('interventions.decide')
            && RecipientResolver::isRecipient($user, $form)
            && $user->id !== $intervention->requested_by;
    }

    /** Who may read one intervention: its requester, or a member of a recipient unit who may decide. */
    public static function canSee(User $user, Intervention $intervention): bool
    {
        if ($intervention->requested_by === $user->id) {
            return true;
        }
        $form = $intervention->submission?->form;

        return $form !== null && $user->hasPermissionTo('interventions.decide') && RecipientResolver::isRecipient($user, $form);
    }

    /** The caller's view of one intervention, else `404` (it does not exist for anyone else). */
    public static function visible(User $user, int $id): Intervention
    {
        $intervention = Intervention::query()->with(self::RELATIONS)->find($id);
        if ($intervention === null || ! self::canSee($user, $intervention)) {
            throw AppException::notFound();
        }

        return $intervention;
    }

    public const RELATIONS = [
        'submission.form.audiences', 'submission.period', 'submission.district', 'submission.zone', 'submission.church',
        'requester:id,name', 'decider:id,name',
    ];

    /**
     * The list (L245.1), in SQL: `mine` the caller's own requests, `to_decide` those on the reports
     * of forms the caller receives (with `interventions.decide`, never the caller's own); without a
     * scope, both. `approved` lists live grants only; `expired` adds the grants whose end has passed
     * before the nightly task marked them, as each row shows.
     */
    public static function listQuery(User $user, ?string $scope, ?string $status): Builder
    {
        $mine = fn (Builder $q) => $q->where('requested_by', $user->id);
        $forms = $user->hasPermissionTo('interventions.decide')
            ? Form::query()->with('audiences')->get()->filter(fn (Form $f) => RecipientResolver::isRecipient($user, $f))->pluck('id')->all()
            : [];
        $toDecide = fn (Builder $q) => $q->where('requested_by', '!=', $user->id)
            ->whereIn('submission_id', Submission::query()->whereIn('form_id', $forms === [] ? [0] : $forms)->select('id'));

        $query = Intervention::query()->with(self::RELATIONS);
        match ($scope) {
            'mine' => $mine($query),
            'to_decide' => $toDecide($query),
            default => $query->where(fn (Builder $q) => $q->where(fn (Builder $m) => $mine($m))->orWhere(fn (Builder $d) => $toDecide($d))),
        };
        match ($status) {
            null => null,
            'approved' => $query->where('status', 'approved')->where('expires_at', '>', now()),
            'expired' => $query->where(fn (Builder $q) => $q->where('status', 'expired')
                ->orWhere(fn (Builder $a) => $a->where('status', 'approved')->where('expires_at', '<=', now()))),
            default => $query->where('status', $status),
        };

        return $query->orderByDesc('id');
    }

    public static function approve(Intervention $intervention, User $user, int $hours): Intervention
    {
        return self::decide($intervention, $user, 'approved', null, $hours);
    }

    public static function refuse(Intervention $intervention, User $user, ?string $note): Intervention
    {
        return self::decide($intervention, $user, 'refused', $note, null);
    }

    public static function revoke(Intervention $intervention, User $user): Intervention
    {
        if (! self::canDecide($user, $intervention)) {
            throw AppException::forbidden();
        }
        if (! $intervention->isLive()) {
            throw AppException::invalid('intervention_not_live', 'intervention');
        }

        return DB::transaction(function () use ($intervention, $user) {
            $intervention->update(['status' => 'revoked', 'expires_at' => now()]);
            AuditLogger::record('intervention.revoke', $intervention->conference_id, $user->id, 'intervention', $intervention->id, [
                'submission_id' => $intervention->submission_id,
            ]);
            // L256.11: the requester is told of a revoke too.
            self::tellRequester($intervention, 'revoked', null);

            return $intervention->refresh();
        });
    }

    /** The requester takes back a request still waiting (L245.1). */
    public static function withdraw(Intervention $intervention, User $user): Intervention
    {
        if ($intervention->requested_by !== $user->id) {
            throw AppException::forbidden();
        }
        if ($intervention->status !== 'pending') {
            throw AppException::conflict('not_pending');
        }
        $intervention->update(['status' => 'withdrawn']);
        AuditLogger::record('intervention.withdraw', $intervention->conference_id, $user->id, 'intervention', $intervention->id, [
            'submission_id' => $intervention->submission_id,
        ]);

        return $intervention->refresh();
    }

    /** Nightly (L245.1): approved grants whose end has passed become `expired`, each audited. */
    public static function expire(): int
    {
        $count = 0;
        Intervention::query()->where('status', 'approved')->where('expires_at', '<=', now())->orderBy('id')
            ->each(function (Intervention $i) use (&$count) {
                $i->update(['status' => 'expired']);
                AuditLogger::record('intervention.expire', $i->conference_id, null, 'intervention', $i->id, [
                    'submission_id' => $i->submission_id, 'expired_at' => $i->expires_at?->toIso8601String(),
                ]);
                $count++;
            });

        return $count;
    }

    private static function decide(Intervention $intervention, User $user, string $status, ?string $note, ?int $hours): Intervention
    {
        if (! self::canDecide($user, $intervention)) {
            throw AppException::forbidden();
        }

        return DB::transaction(function () use ($intervention, $user, $status, $note, $hours) {
            // L265.5: read again under a lock, so of two decisions at once only the first passes.
            $locked = Intervention::query()->whereKey($intervention->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'pending') {
                throw AppException::conflict('not_pending');
            }
            $intervention->setRawAttributes($locked->getAttributes(), true);
            $intervention->update([
                'status' => $status, 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $note,
                'grant_hours' => $hours, 'expires_at' => $hours ? now()->addHours($hours) : null,
            ]);
            AuditLogger::record('intervention.'.($status === 'approved' ? 'approve' : 'refuse'), $intervention->conference_id, $user->id, 'intervention', $intervention->id, [
                'submission_id' => $intervention->submission_id, 'hours' => $hours,
            ]);
            self::tellRequester($intervention, $status, $note);

            return $intervention->refresh();
        });
    }

    /** `intervention_decided {intervention_id, decision}` (G9: it opens the requester's request). */
    private static function tellRequester(Intervention $intervention, string $decision, ?string $note): void
    {
        $submission = $intervention->submission;
        NotificationService::notify([$intervention->requested_by], $intervention->conference_id, 'intervention_decided',
            ['decision' => $decision, 'reference' => (string) $submission?->reference_no,
                'subject' => $submission ? SubmissionService::subjectName($submission) : '', 'note' => (string) $note],
            ['intervention_id' => $intervention->id, 'decision' => $decision]);
    }

    /** The requester's live grant, else `403` (anyone else) or `422 intervention_not_live`. */
    private static function liveFor(Intervention $intervention, User $user): Submission
    {
        if ($intervention->requested_by !== $user->id) {
            throw AppException::forbidden();
        }
        if (! $intervention->isLive()) {
            throw AppException::invalid('intervention_not_live', 'intervention');
        }

        return Submission::withoutGlobalScope('conference')->with(['form', 'period', 'district', 'zone', 'church', 'formVersion'])
            ->findOrFail($intervention->submission_id);
    }

    private static function audit(Intervention $intervention, User $user, Submission $submission, string $format): void
    {
        AuditLogger::record('intervention.view', $intervention->conference_id, $user->id, 'submission', $submission->id, [
            'intervention_id' => $intervention->id, 'reference_no' => $submission->reference_no, 'format' => $format,
        ]);
    }

    /**
     * The read-only report for the requester while the intervention is live. Giving sections keep
     * their figures (the recipient approved the look) but member names are masked (D69).
     *
     * @return array<string, mixed>
     */
    public static function view(Intervention $intervention, User $user): array
    {
        $submission = self::liveFor($intervention, $user);
        $definition = $submission->formVersion->definition;
        $answers = GivingAccess::maskNames($definition, $submission->answers ?? []);
        if (GivingAccess::givingSections($definition) !== []) {
            // G1: the figures of a giving section are never cached, even with the names masked.
            GivingAccess::shown();
        }
        self::audit($intervention, $user, $submission, 'report');

        return [
            'id' => $submission->id,
            'reference_no' => $submission->reference_no,
            'status' => $submission->status,
            'form' => ['id' => $submission->form->id, 'key' => $submission->form->key, 'name' => $submission->form->name, 'display_name' => $submission->form->displayName()],
            'period' => ['id' => $submission->period->id, 'label' => $submission->period->label],
            'subject' => SubmissionService::subjectName($submission),
            'definition' => FormLabels::overlay($definition, $submission->form->key, (int) $submission->conference_id),
            'answers' => $answers,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'read_only' => true,
            'expires_at' => $intervention->expires_at?->toIso8601String(),
        ];
    }

    /**
     * L245.3: the paper view (D9, D30) of a live grant, for the requester: the paper model of
     * `GET /submissions/{id}/paper` with members' names masked (D69), no verify code and no QR
     * (L256.10: either would open the report again outside the grant). Built from a copy of the
     * report that is never saved; no section cut and no giving read (the look is an intervention
     * view, audited as one).
     *
     * @return array<string, mixed>
     */
    public static function paper(Intervention $intervention, User $user, string $locale): array
    {
        $submission = self::liveFor($intervention, $user);
        $masked = clone $submission;
        $masked->setAttribute('answers', GivingAccess::maskNames($submission->formVersion->definition, $submission->answers ?? []));
        $paper = PaperData::build($masked, null, $locale, null, 'intervention');
        $paper['qr'] = null;
        $paper['footer']['verify'] = null;
        $paper['read_only'] = true;
        $paper['expires_at'] = $intervention->expires_at?->toIso8601String();
        // Report content, names hidden or not: never kept by a browser or a proxy (G1, NoStoreGiving).
        GivingAccess::shown();
        self::audit($intervention, $user, $submission, 'paper');

        return $paper;
    }

    /**
     * The looks at each intervention's report: `intervention.view` entries by its requester on its
     * report (the read index serves user, action, subject), matched on `meta.intervention_id`.
     *
     * @param  Collection<int, Intervention>  $interventions
     * @return array<int, list<AuditLog>> by intervention id, newest first
     */
    public static function viewsOf(Collection $interventions): array
    {
        if ($interventions->isEmpty()) {
            return [];
        }
        $entries = AuditLog::query()->where('action', 'intervention.view')->where('subject_type', 'submission')
            ->whereIn('conference_id', $interventions->pluck('conference_id')->unique()->values())
            ->whereIn('user_id', $interventions->pluck('requested_by')->unique()->values())
            ->whereIn('subject_id', $interventions->pluck('submission_id')->map(fn ($id) => (string) $id)->unique()->values())
            ->orderByDesc('id')->get();
        $by = [];
        foreach ($entries as $entry) {
            $id = (int) ($entry->meta['intervention_id'] ?? 0);
            if ($id > 0) {
                $by[$id][] = $entry;
            }
        }

        return $by;
    }

    /**
     * @param  list<AuditLog>  $views
     * @return array<string, mixed>
     */
    public static function present(Intervention $i, ?User $viewer = null, ?array $views = null): array
    {
        $s = $i->submission;
        $views ??= self::viewsOf(collect([$i]))[$i->id] ?? [];
        $live = $i->isLive();
        $status = $i->status === 'approved' && ! $live ? 'expired' : $i->status;
        $mine = $viewer !== null && $i->requested_by === $viewer->id;
        $decides = $viewer !== null && self::canDecide($viewer, $i);

        return [
            'id' => $i->id, 'status' => $status,
            'submission' => $s ? [
                'id' => $s->id, 'reference_no' => $s->reference_no, 'form' => $s->form?->name,
                'form_display_name' => $s->form?->displayName(), 'period' => $s->period?->label, 'period_id' => $s->period_id, // L214.3
                'subject' => self::subject($s),
                'zone' => $s->zone ? ['id' => $s->zone->id, 'name' => $s->zone->name] : null,
                'district' => $s->district ? ['id' => $s->district->id, 'name' => $s->district->name] : null,
            ] : null,
            'requester' => $i->requester ? ['id' => $i->requester->id, 'name' => $i->requester->name] : null,
            'requester_kind' => $i->requester_kind, 'reason' => $i->reason,
            'decided_by' => $i->decider ? ['id' => $i->decider->id, 'name' => $i->decider->name] : null,
            'decided_at' => $i->decided_at?->toIso8601String(), 'decision_note' => $i->decision_note,
            'grant_hours' => $i->grant_hours, 'expires_at' => $i->expires_at?->toIso8601String(),
            'requested_at' => $i->created_at?->toIso8601String(),
            'views' => ['count' => count($views), 'last_at' => isset($views[0]) ? $views[0]->created_at?->toIso8601String() : null],
            'can' => [
                'approve' => $decides && $i->status === 'pending',
                'refuse' => $decides && $i->status === 'pending',
                'revoke' => $decides && $live,
                'withdraw' => $mine && $i->status === 'pending',
                'open' => $mine && $live && $viewer->hasPermissionTo('interventions.request'),
            ],
        ];
    }

    /** @return array{type: string, id: ?int, name: string} */
    private static function subject(Submission $s): array
    {
        return [
            'type' => (string) $s->subject_type,
            'id' => match ($s->subject_type) {
                'church' => $s->church_id,
                'zone' => $s->zone_id,
                default => $s->district_id,
            },
            'name' => SubmissionService::subjectName($s),
        ];
    }
}
