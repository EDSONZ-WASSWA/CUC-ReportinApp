<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Models\Submission;
use App\Models\SubmissionSignoff;
use App\Models\User;
use App\Services\Treasury\SignOffRequirements;
use App\Services\Treasury\TreasuryRollups;
use Illuminate\Support\Facades\DB;

/**
 * D3: only the church treasurer (or assistant, D63) and the district pastor (or an associate, D24)
 * confirm a treasury report. The treasurer's send is their confirmation; the pastor confirms or
 * returns it. Both present and not cleared = finalised.
 */
final class SignOffService
{
    public const TREASURER = 'treasurer';

    public const PASTOR = 'pastor';

    /** On send of a treasury form by a treasurer of the church: the treasurer side. */
    public static function recordSend(Submission $submission, User $user): void
    {
        if (! $submission->form->requires_sign_off || ! $user->currentChurchIds()->contains((int) $submission->church_id)) {
            return;
        }
        self::sign($submission, $user, self::TREASURER);
    }

    public static function pastorSignOff(Submission $submission, User $user): Submission
    {
        if (! $submission->form->requires_sign_off) {
            throw AppException::invalid('not_a_treasury_form', 'submission');
        }
        if ($submission->status !== 'submitted') {
            throw AppException::invalid('not_submitted', 'submission');
        }
        if (! $user->hasPermissionTo('reports.sign_off') || ! $user->currentDistrictIds()->contains((int) $submission->district_id)) {
            throw AppException::forbidden();
        }

        return DB::transaction(function () use ($submission, $user) {
            // L315.5.8: the church row, then the report, so the slip is checked where no removal can cross it.
            SubmissionEditService::lockTreasuryChurch($submission);
            $submission = Submission::withoutGlobalScope('conference')->lockForUpdate()->findOrFail($submission->id);
            if ($submission->status !== 'submitted') {
                throw AppException::invalid('not_submitted', 'submission');
            }
            // L315.4 (B20): a week of an audited period is not confirmed again.
            SubmissionEditService::assertNotAudited($submission);
            // Phase 11 (L305.2): the version's `sign_off_requires` (the deposit slip) is met first.
            $missing = SignOffRequirements::firstMissing($submission);
            if ($missing !== null) {
                throw AppException::conflict('deposit_slip_required', ['field' => $missing]);
            }
            self::sign($submission, $user, self::PASTOR);
            AuditLogger::record('submission.sign_off', $submission->conference_id, $user->id, 'submission', $submission->id, [
                'reference_no' => $submission->reference_no, 'side' => self::PASTOR,
            ]);

            return $submission->refresh();
        });
    }

    /** N4 (recommended, unconfirmed): an edit or a return clears the pastor's confirmation; it is asked again. */
    public static function clear(Submission $submission, string $reason, array $sides = [self::TREASURER, self::PASTOR]): void
    {
        $live = SubmissionSignoff::query()->where('submission_id', $submission->id)->whereIn('side', $sides)->whereNull('cleared_at');
        // L315.4: nothing reopens an audited period; a confirmation there is never cleared.
        if ((clone $live)->exists()) {
            SubmissionEditService::assertNotAudited($submission);
        }
        $cleared = $live->update(['cleared_at' => now(), 'cleared_reason' => $reason]);
        if ($cleared > 0 && $submission->finalised_at !== null) {
            $submission->forceFill(['finalised_at' => null])->save();
            // Phase 11 (L307.1): the week's totals stop counting until it is final again.
            TreasuryRollups::markNotFinal($submission);
        }
    }

    /**
     * L175: a church's treasury report waits for its district's pastor or an associate (D3, D24):
     * when it is sent, sent again after a return, or edited after it was sent, they are told (not
     * the sender).
     */
    public static function notifyWaiting(Submission $submission, User $sender): void
    {
        if (! $submission->form->requires_sign_off || $submission->subject_type !== 'church' || $submission->district_id === null) {
            return;
        }
        $pastors = User::query()->where('status', 'approved')->whereKeyNot($sender->id)
            ->whereHas('postings', fn ($q) => $q->activePastorate()->where('district_id', $submission->district_id))
            ->get(['id']);
        NotificationService::notify($pastors, $submission->conference_id, 'sign_off_waiting', [
            'form' => $submission->form->displayName(),
            'name' => $sender->name,
            'reference' => (string) $submission->reference_no,
            'subject' => SubmissionService::subjectName($submission),
        ], ['submission_id' => $submission->id]);
    }

    /**
     * The summaries of many reports in one query (the pending list).
     *
     * @param  iterable<Submission>  $submissions
     * @return array<int, array{treasurer: ?array, pastor: ?array, finalised_at: ?string}> by submission id
     */
    public static function summaries(iterable $submissions): array
    {
        $byId = collect($submissions)->keyBy('id');
        $live = $byId->isEmpty() ? collect() : SubmissionSignoff::query()->with('user:id,name')->whereIn('submission_id', $byId->keys())
            ->whereNull('cleared_at')->get()->groupBy('submission_id');
        // L315.5.7: the slips, receipts and marks of all the reports in a few queries.
        $extra = SignOffRequirements::summaries($byId->values()->all());
        $out = [];
        foreach ($byId as $id => $submission) {
            $sides = $live->get($id, collect())->keyBy('side');
            $side = fn (string $s) => $sides->has($s) ? ['by' => $sides[$s]->user?->name, 'at' => $sides[$s]->signed_at->toIso8601String()] : null;
            $out[$id] = ['treasurer' => $side(self::TREASURER), 'pastor' => $side(self::PASTOR), 'finalised_at' => $submission->finalised_at?->toIso8601String()]
                + ($extra[$id] ?? []);
        }

        return $out;
    }

    /** @return array{treasurer: ?array, pastor: ?array, finalised_at: ?string, requires?: list<array>, deposit_slip_missing?: bool, conference_receipt?: ?array, audited?: ?array} */
    public static function summary(Submission $submission): array
    {
        $live = SubmissionSignoff::query()->with('user:id,name')->where('submission_id', $submission->id)
            ->whereNull('cleared_at')->get()->keyBy('side');
        $side = fn (string $s) => $live->has($s) ? ['by' => $live[$s]->user?->name, 'at' => $live[$s]->signed_at->toIso8601String()] : null;

        return ['treasurer' => $side(self::TREASURER), 'pastor' => $side(self::PASTOR), 'finalised_at' => $submission->finalised_at?->toIso8601String()]
            + SignOffRequirements::summary($submission);
    }

    private static function sign(Submission $submission, User $user, string $side): void
    {
        self::clear($submission, 'replaced', [$side]);
        SubmissionSignoff::query()->create([
            'conference_id' => $submission->conference_id, 'submission_id' => $submission->id,
            'side' => $side, 'user_id' => $user->id, 'signed_at' => now(),
        ]);
        $sides = SubmissionSignoff::query()->where('submission_id', $submission->id)->whereNull('cleared_at')->pluck('side')->unique();
        if ($sides->contains(self::TREASURER) && $sides->contains(self::PASTOR)) {
            $submission->forceFill(['finalised_at' => now()])->save();
            // Phase 11 (L307.1): a final weekly report writes its totals by fund.
            TreasuryRollups::writeFinal($submission);
        }
    }
}
