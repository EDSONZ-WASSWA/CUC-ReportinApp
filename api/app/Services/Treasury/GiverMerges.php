<?php

namespace App\Services\Treasury;

use App\Exceptions\AppException;
use App\Models\Church;
use App\Models\Giver;
use App\Models\GiverMergeProposal;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Support\Access;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Duplicates on a givers list (D93, L303.4): the church's treasurer proposes "keep A, merge B into
 * A"; the district pastor or an associate confirms or refuses. On confirmation B points to A: the
 * list and future picks show A, sent reports keep B's name, and the ledgers and the register count
 * B's rows under A. Every step is audited with ids only.
 */
final class GiverMerges
{
    public static function propose(User $actor, Church $church, int $keepId, int $mergeId, ?string $note): GiverMergeProposal
    {
        if (! TreasuryAccess::isTreasurerOf($actor, (int) $church->id)) {
            throw AppException::forbidden();
        }
        if ($keepId === $mergeId) {
            throw AppException::invalid('validation_failed', 'merge_id');
        }

        return DB::transaction(function () use ($actor, $church, $keepId, $mergeId, $note) {
            $givers = Giver::query()->where('church_id', $church->id)->whereIn('id', [$keepId, $mergeId])->lockForUpdate()->get()->keyBy('id');
            foreach ([$keepId => 'keep_id', $mergeId => 'merge_id'] as $id => $field) {
                $giver = $givers->get($id) ?? throw AppException::invalid('giver_not_in_church', $field);
                if ($giver->merged_into_id !== null) {
                    throw AppException::conflict('giver_merged');
                }
                if ($giver->anonymised_at !== null) {
                    throw AppException::conflict('giver_anonymised');
                }
            }
            $open = GiverMergeProposal::query()->where('church_id', $church->id)->where('status', GiverMergeProposal::PENDING)
                ->where(fn ($q) => $q->where(fn ($a) => $a->where('keep_giver_id', $keepId)->where('merge_giver_id', $mergeId))
                    ->orWhere(fn ($b) => $b->where('keep_giver_id', $mergeId)->where('merge_giver_id', $keepId)))
                ->exists();
            if ($open) {
                throw AppException::conflict('merge_pending');
            }
            $proposal = GiverMergeProposal::query()->create([
                'conference_id' => $church->conference_id, 'church_id' => $church->id,
                'keep_giver_id' => $keepId, 'merge_giver_id' => $mergeId,
                'status' => GiverMergeProposal::PENDING, 'note' => self::note($note), 'proposed_by' => $actor->id,
            ]);
            AuditLogger::record('giver.merge.propose', $church->conference_id, $actor->id, 'giver_merge', $proposal->id, [
                'church_id' => $church->id, 'keep_id' => $keepId, 'merge_id' => $mergeId,
            ]);
            NotificationService::notify(self::pastors($church), $church->conference_id, 'giver_merge_proposed',
                ['church' => $church->name, 'name' => $actor->name], ['church_id' => $church->id, 'giver_merge_id' => $proposal->id]);

            return $proposal;
        });
    }

    public static function confirm(User $actor, GiverMergeProposal $proposal): GiverMergeProposal
    {
        return self::decide($actor, $proposal, 'confirmed', null);
    }

    public static function refuse(User $actor, GiverMergeProposal $proposal, string $note): GiverMergeProposal
    {
        return self::decide($actor, $proposal, 'refused', $note);
    }

    public static function withdraw(User $actor, GiverMergeProposal $proposal): GiverMergeProposal
    {
        return DB::transaction(function () use ($actor, $proposal) {
            $locked = GiverMergeProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            if ((int) $locked->proposed_by !== (int) $actor->id) {
                throw AppException::notFound();
            }
            if ($locked->status !== GiverMergeProposal::PENDING) {
                throw AppException::conflict('merge_decided');
            }
            $locked->forceFill(['status' => 'withdrawn', 'decided_by' => $actor->id, 'decided_at' => now()])->save();
            AuditLogger::record('giver.merge.withdraw', $locked->conference_id, $actor->id, 'giver_merge', $locked->id, ['church_id' => $locked->church_id]);

            return $locked;
        });
    }

    /** The proposals a person may read: their churches (treasurer), districts (pastors), or all they read giving of. */
    public static function visibleTo(User $user, ?string $status, ?int $churchId): Collection
    {
        if (! $user->hasPermissionTo('givers.view') || ! $user->hasPermissionTo('giving.view')) {
            return collect();
        }
        $query = GiverMergeProposal::query()->with(['keep', 'merge', 'church', 'proposer:id,name', 'decider:id,name'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($churchId, fn ($q) => $q->where('church_id', $churchId));
        // L315.5.2: the reader's churches in the query (ChurchPolicy::viewGiving's rule), before the limit.
        if (! $user->hasAnyRole(Access::OFFICERS)) {
            $churchIds = $user->currentChurchIds()->merge(TreasuryAccess::auditedChurchIds($user))->map(fn ($id) => (int) $id)->unique()->values()->all();
            $districtIds = $user->currentDistrictIds()->map(fn ($id) => (int) $id)->all();
            $query->where(fn ($q) => $q->whereIn('church_id', $churchIds === [] ? [0] : $churchIds)
                ->orWhereIn('church_id', Church::withTrashed()->whereIn('district_id', $districtIds === [] ? [0] : $districtIds)->select('id')));
        }
        $query->latest('id')->limit(200);

        return $query->get()->filter(fn (GiverMergeProposal $p) => $p->church !== null && TreasuryAccess::readsGivers($user, $p->church))->values();
    }

    /** @return array<string, mixed> */
    public static function present(GiverMergeProposal $p): array
    {
        return [
            'id' => $p->id,
            'church_id' => $p->church_id,
            'keep' => $p->keep ? Givers::present($p->keep) : null,
            'merge' => $p->merge ? Givers::present($p->merge) : null,
            'note' => $p->note,
            'status' => $p->status,
            'proposed_by' => $p->proposer ? ['id' => $p->proposer->id, 'name' => $p->proposer->name] : null,
            'proposed_at' => $p->created_at?->toIso8601String(),
            'decided_by' => $p->decider ? ['id' => $p->decider->id, 'name' => $p->decider->name] : null,
            'decided_at' => $p->decided_at?->toIso8601String(),
            'decision_note' => $p->decision_note,
        ];
    }

    /** The district's pastor and associates today (D3, D24): they decide. */
    public static function pastors(Church $church): Collection
    {
        return User::query()->where('status', 'approved')
            ->whereHas('postings', fn ($q) => $q->activePastorate()->where('district_id', $church->district_id))
            ->get(['id']);
    }

    private static function decide(User $actor, GiverMergeProposal $proposal, string $status, ?string $note): GiverMergeProposal
    {
        return DB::transaction(function () use ($actor, $proposal, $status, $note) {
            $locked = GiverMergeProposal::query()->with('church')->lockForUpdate()->findOrFail($proposal->id);
            if ($locked->church === null || ! TreasuryAccess::isPastorOf($actor, $locked->church) || ! $actor->hasPermissionTo('givers.merge.confirm')) {
                throw AppException::notFound();
            }
            if ($locked->status !== GiverMergeProposal::PENDING) {
                throw AppException::conflict('merge_decided');
            }
            if ($status === 'confirmed') {
                $givers = Giver::query()->whereIn('id', [$locked->keep_giver_id, $locked->merge_giver_id])->lockForUpdate()->get()->keyBy('id');
                $keep = $givers->get($locked->keep_giver_id);
                $merge = $givers->get($locked->merge_giver_id);
                if ($keep === null || $merge === null || $keep->merged_into_id !== null || $merge->merged_into_id !== null) {
                    throw AppException::conflict('giver_merged');
                }
                $merge->forceFill(['merged_into_id' => $keep->id, 'merged_at' => now()])->save();
                // Givers merged into B earlier now count under A too (one step, never a chain).
                Giver::query()->where('merged_into_id', $merge->id)->update(['merged_into_id' => $keep->id]);
            }
            $locked->forceFill(['status' => $status, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => self::note($note)])->save();
            AuditLogger::record($status === 'confirmed' ? 'giver.merge.confirm' : 'giver.merge.refuse', $locked->conference_id, $actor->id, 'giver_merge', $locked->id, [
                'church_id' => $locked->church_id, 'keep_id' => $locked->keep_giver_id, 'merge_id' => $locked->merge_giver_id,
            ]);
            NotificationService::notify([$locked->proposed_by], $locked->conference_id, 'giver_merge_decided', [
                'church' => $locked->church->name, 'name' => $actor->name,
                'decision' => __($status === 'confirmed' ? 'cuc.treasury.decision_confirmed' : 'cuc.treasury.decision_refused'),
            ], ['church_id' => $locked->church_id, 'giver_merge_id' => $locked->id]);

            return $locked;
        });
    }

    private static function note(?string $note): ?string
    {
        $note = $note === null ? null : trim($note);

        return $note === '' || $note === null ? null : mb_substr($note, 0, 500);
    }
}
