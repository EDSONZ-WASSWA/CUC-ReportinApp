<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Models\Posting;
use App\Models\User;
use App\Support\Access;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Deciding on registrations (section 11.4). Callers are authorised by the users.approve permission
 * in the controller; this service enforces the business rules and the conference boundary.
 */
final class ApprovalService
{
    /** Registrations of the approver's conference still waiting for a decision, oldest first. */
    public function pending(User $approver): Collection
    {
        $users = User::query()
            ->where('conference_id', $approver->conference_id)
            ->where('status', 'pending')
            ->with(['postings' => fn ($q) => $q->where('status', 'pending')->with('district.zone')])
            ->oldest()
            ->limit(100)
            ->get();

        $activePastorDistricts = Posting::query()
            ->where('position', 'district_pastor')->where('status', 'active')
            ->pluck('district_id')->flip();

        return $users->map(function (User $u) use ($activePastorDistricts) {
            $claim = $u->postings->first();

            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'requested_at' => $u->created_at?->toIso8601String(),
                'district' => $claim?->district?->name,
                'zone' => $claim?->district?->zone?->name,
                'position' => $claim?->position,
                'conflict' => $claim?->position === 'district_pastor' && $activePastorDistricts->has($claim->district_id),
            ];
        });
    }

    public function approve(User $approver, int $targetId): User
    {
        try {
            return DB::transaction(function () use ($approver, $targetId) {
                $target = $this->lockPending($approver, $targetId);

                $claim = Posting::query()->where('user_id', $target->id)->where('status', 'pending')->lockForUpdate()->first()
                    ?? throw AppException::conflict('no_claim');

                if ($claim->position === 'district_pastor') {
                    $taken = Posting::query()->where('district_id', $claim->district_id)
                        ->where('position', 'district_pastor')->where('status', 'active')
                        ->where('user_id', '!=', $target->id)->exists();
                    if ($taken) {
                        throw AppException::conflict('district_pastor_taken', ['district_id' => $claim->district_id]);
                    }
                }

                $claim->update(['status' => 'active', 'starts_on' => now()->toDateString()]);
                $this->assignRole($target, $claim->position === 'district_pastor' ? Access::DISTRICT_PASTOR : Access::ASSOCIATE_PASTOR);
                $target->update(['status' => 'approved', 'decided_by' => $approver->id, 'decided_at' => now(), 'decision_note' => null]);

                Notifier::send([$target->id], $target->conference_id, 'account_approved');
                AuditLogger::record('user.approve', $approver->conference_id, $approver->id, 'user', $target->id, [
                    'district_id' => $claim->district_id, 'position' => $claim->position,
                ]);

                return $target;
            });
        } catch (UniqueConstraintViolationException) {
            // Two approvals racing for one district: the database index has the final word.
            throw AppException::conflict('district_pastor_taken');
        }
    }

    public function reject(User $approver, int $targetId, ?string $reason): User
    {
        return DB::transaction(function () use ($approver, $targetId, $reason) {
            $target = $this->lockPending($approver, $targetId);

            Posting::query()->where('user_id', $target->id)->where('status', 'pending')->update(['status' => 'rejected']);
            $target->update(['status' => 'rejected', 'decided_by' => $approver->id, 'decided_at' => now(), 'decision_note' => $reason]);

            Notifier::send([$target->id], $target->conference_id, 'account_rejected', [
                'reason' => $reason ?: __('cuc.defaults.rejection_reason'),
            ]);
            AuditLogger::record('user.reject', $approver->conference_id, $approver->id, 'user', $target->id, ['reason' => $reason]);

            return $target;
        });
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

    private function assignRole(User $user, string $role): void
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($user->conference_id);
        $user->unsetRelation('roles');
        $user->assignRole($role);
        $registrar->setPermissionsTeamId($previous);
    }
}
