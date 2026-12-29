<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Models\Church;
use App\Models\Posting;
use App\Models\User;
use App\Services\Accounts\AccountControl;
use App\Services\Postings\PostingRules;
use App\Services\Postings\PostingService;
use App\Support\Access;
use App\Support\ConferenceClock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deciding on registrations (section 11.4, D19, D31, D37). Pastor registrations are decided by the
 * IT admin (users.approve); treasurer registrations by the pastorate of the church's district
 * (treasurers.approve). A post that is already held is shown as a warning, never refused (D31:
 * overlap is allowed during handovers; the to-fix list shows it until resolved).
 */
final class ApprovalService
{
    /** Pastor registrations of the approver's conference waiting for a decision, oldest first. */
    public function pending(User $approver): Collection
    {
        $users = User::query()
            ->where('conference_id', $approver->conference_id)
            ->where('status', 'pending')
            ->whereHas('postings', fn ($q) => $q->where('status', 'pending')->where('post_type', Posting::TYPE_DISTRICT))
            ->with(['postings' => fn ($q) => $q->where('status', 'pending')->with('district.zone')])
            ->oldest()
            ->limit(100)
            ->get();

        $activePastorDistricts = Posting::query()->activePastorate()
            ->where('position', Posting::DISTRICT_PASTOR)->pluck('district_id')->flip();
        $ledZones = Posting::query()->current()->where('post_type', Posting::TYPE_ZONE)->pluck('zone_id')->flip();

        return $users->map(function (User $u) use ($activePastorDistricts, $ledZones) {
            $claim = $u->postings->first();
            $claimsZone = (bool) ($claim?->claims_zone_leadership);

            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'requested_at' => $u->created_at?->toIso8601String(),
                'district' => $claim?->district?->name,
                'zone' => $claim?->district?->zone?->name,
                'zone_type' => $claim?->district?->zone?->type,
                'position' => $claim?->position,
                // Warnings only (D31): approving adds a second holder until the old one is ended.
                'conflict' => $claim?->position === Posting::DISTRICT_PASTOR && $activePastorDistricts->has($claim->district_id),
                'claims_zone_leadership' => $claimsZone,
                'zone_leadership_conflict' => $claimsZone && $claim?->district?->zone_id !== null
                    && $ledZones->has($claim->district->zone_id),
            ];
        });
    }

    public function approve(User $approver, int $targetId): User
    {
        return DB::transaction(function () use ($approver, $targetId) {
            $target = $this->lockPending($approver, $targetId);

            $claim = Posting::query()->where('user_id', $target->id)->where('status', 'pending')
                ->where('post_type', Posting::TYPE_DISTRICT)->lockForUpdate()->first()
                ?? throw AppException::conflict('no_claim');

            $claim->update(['status' => 'active', 'starts_on' => ConferenceClock::today()]);
            PostingService::assignRole($target, $claim->position === Posting::DISTRICT_PASTOR ? Access::DISTRICT_PASTOR : Access::ASSOCIATE_PASTOR, $approver, $claim->id);
            $warnings = PostingRules::warningsFor($claim);
            if ($claim->claims_zone_leadership && $claim->district?->zone_id) {
                // L265.8: announced as any posting the IT admin opens (L241.2).
                $zonePosting = PostingService::open([
                    'conference_id' => $target->conference_id, 'user_id' => $target->id,
                    'post_type' => Posting::TYPE_ZONE, 'position' => Posting::ZONE_LEADER,
                    'zone_id' => $claim->district->zone_id,
                ], $approver, true);
                $warnings = [...$warnings, ...$zonePosting->warnings];
            }
            $target->update(['status' => 'approved', 'decided_by' => $approver->id, 'decided_at' => now(), 'decision_note' => null]);

            Notifier::send([$target->id], $target->conference_id, 'account_approved');
            AuditLogger::record('user.approve', $approver->conference_id, $approver->id, 'user', $target->id, [
                'district_id' => $claim->district_id, 'position' => $claim->position, 'warnings' => array_values(array_unique($warnings)),
            ]);
            // L265.8 (N1): the approval opens a district's reports and giving, so it is announced as
            // any account the IT admin opens is (L241.2): on the officers' feed and to the district's
            // pastors, who know their colleagues. The account asked to register: `account_approved`
            // is its one notice.
            $target->unsetRelation('roles');
            AccountControl::changed($approver, $target, 'registration_approved', AccountControl::postingBrief($claim), tellAccount: false);
            $this->tellDistrict($target, $claim);

            return $target;
        });
    }

    /**
     * L265.8: the district pastor and associates of the district (current postings, approved, not the
     * new account) are told in the app who was approved into their district, as what, and where.
     */
    private function tellDistrict(User $target, Posting $claim): void
    {
        $colleagues = Posting::query()->activePastorate()->where('district_id', $claim->district_id)
            ->where('user_id', '!=', $target->id)
            ->whereHas('user', fn ($q) => $q->where('status', 'approved'))
            ->distinct()->pluck('user_id')->all();
        if ($colleagues === []) {
            return;
        }
        $church = $claim->church?->name;
        NotificationService::notify($colleagues, $target->conference_id, 'registration_approved_in_district', [
            'name' => $target->name,
            'role' => __('cuc.accounts.role.'.($claim->position === Posting::ASSOCIATE_PASTOR ? Posting::ASSOCIATE_PASTOR : Posting::DISTRICT_PASTOR)),
            'district' => (string) $claim->district?->name,
            'church' => $church !== null ? __('cuc.accounts.in_church', ['church' => $church]) : '',
        ], ['user_id' => $target->id, 'district_id' => $claim->district_id]);
    }

    public function reject(User $approver, int $targetId, ?string $reason): User
    {
        return DB::transaction(function () use ($approver, $targetId, $reason) {
            $target = $this->lockPending($approver, $targetId);
            // D37: a church treasurer's registration is decided by the district pastorate only
            // (rejectTreasurer); the IT admin may suspend or correct the account, not refuse it.
            $treasurerClaim = Posting::query()->where('user_id', $target->id)->where('status', 'pending')
                ->where('post_type', Posting::TYPE_CHURCH)->exists();
            if ($treasurerClaim) {
                throw AppException::notFound();
            }

            return $this->rejectLocked($approver, $target, $reason);
        });
    }

    // ---- Treasurer registrations (D37) ----

    /** Treasurer claims on churches of the approver's districts. */
    public function pendingTreasurers(User $approver): Collection
    {
        $districts = $approver->currentDistrictIds();

        return Posting::query()->where('status', 'pending')->where('post_type', Posting::TYPE_CHURCH)
            ->whereIn('district_id', $districts)
            ->whereHas('user', fn ($q) => $q->where('status', 'pending'))
            ->with(['user', 'church', 'district'])->oldest()->limit(100)->get()
            ->map(fn (Posting $p) => [
                'id' => $p->user->id,
                'name' => $p->user->name,
                'email' => $p->user->email,
                'phone' => $p->user->phone,
                'requested_at' => $p->user->created_at?->toIso8601String(),
                'district' => $p->district?->name,
                'church' => $p->church ? ['id' => $p->church->id, 'name' => $p->church->name] : null,
                'position' => $p->position,
                'warnings' => PostingRules::warningsFor($p),
            ])->values();
    }

    public function approveTreasurer(User $approver, int $targetId): User
    {
        return DB::transaction(function () use ($approver, $targetId) {
            $target = $this->lockPending($approver, $targetId);
            $claim = $this->treasurerClaim($approver, $target);
            // L315.5.8: two approvals for one church are taken one at a time.
            Church::withTrashed()->whereKey($claim->church_id)->lockForUpdate()->first(['id']);
            // Phase 11 (D63, L301.3): one approved holder per seat (treasurer, assistant) and church today.
            $holder = Posting::query()->current()->where('post_type', Posting::TYPE_CHURCH)
                ->where('church_id', $claim->church_id)->where('position', $claim->position)
                ->where('user_id', '!=', $target->id)->with('user:id,name')->lockForUpdate()->first();
            if ($holder !== null && $holder->user !== null) {
                throw new AppException(409, 'treasurer_seat_taken', ['name' => $holder->user->name],
                    details: ['holder' => ['id' => $holder->user->id, 'name' => $holder->user->name]]);
            }
            $warnings = PostingRules::warningsFor($claim);
            $claim->update(['status' => 'active', 'starts_on' => ConferenceClock::today()]);
            PostingService::assignRole($target, Access::CHURCH_TREASURER, $approver, $claim->id);
            $target->update(['status' => 'approved', 'decided_by' => $approver->id, 'decided_at' => now(), 'decision_note' => null]);

            Notifier::send([$target->id], $target->conference_id, 'account_approved');
            AuditLogger::record('user.approve', $approver->conference_id, $approver->id, 'user', $target->id, [
                'church_id' => $claim->church_id, 'position' => $claim->position, 'warnings' => $warnings,
            ]);

            return $target;
        });
    }

    public function rejectTreasurer(User $approver, int $targetId, ?string $reason): User
    {
        return DB::transaction(function () use ($approver, $targetId, $reason) {
            $target = $this->lockPending($approver, $targetId);
            $this->treasurerClaim($approver, $target);

            return $this->rejectLocked($approver, $target, $reason);
        });
    }

    private function treasurerClaim(User $approver, User $target): Posting
    {
        $claim = Posting::query()->where('user_id', $target->id)->where('status', 'pending')
            ->where('post_type', Posting::TYPE_CHURCH)->lockForUpdate()->first()
            ?? throw AppException::notFound();
        if (! $approver->currentDistrictIds()->contains((int) $claim->district_id)) {
            throw AppException::forbidden();
        }

        return $claim;
    }

    private function rejectLocked(User $approver, User $target, ?string $reason): User
    {
        Posting::query()->where('user_id', $target->id)->where('status', 'pending')->update(['status' => 'rejected']);
        $target->update(['status' => 'rejected', 'decided_by' => $approver->id, 'decided_at' => now(), 'decision_note' => $reason]);
        // L207.1: a pending account may hold tokens (it signs in to see its state); they go, recorded.
        RevokedTokens::revokeAll($target, 'rejected');

        Notifier::send([$target->id], $target->conference_id, 'account_rejected', [
            'reason' => $reason ?: __('cuc.defaults.rejection_reason'),
        ]);
        AuditLogger::record('user.reject', $approver->conference_id, $approver->id, 'user', $target->id, ['reason' => $reason]);

        return $target;
    }

    private function lockPending(User $approver, int $targetId): User
    {
        if ($targetId === $approver->id) {
            throw AppException::forbidden('own_registration');
        }
        $target = User::query()->where('conference_id', $approver->conference_id)->lockForUpdate()->find($targetId)
            ?? throw AppException::notFound();
        if ($target->status !== 'pending') {
            throw new AppException(409, 'already_decided', ['status' => $target->status]);
        }

        return $target;
    }
}
