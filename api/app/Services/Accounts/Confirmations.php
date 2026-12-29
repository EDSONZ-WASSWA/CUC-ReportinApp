<?php

namespace App\Services\Accounts;

use App\Exceptions\AppException;
use App\Models\Conference;
use App\Models\Delegation;
use App\Models\District;
use App\Models\Form;
use App\Models\OfficerAssistant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Support\Access;
use App\Support\ConferenceClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * L265.2: an officer assistant's seat and a delegation open report content, so the IT admin only
 * prepares them (L241, D62). They are `pending` and grant nothing until the officer named in them
 * confirms (the seat's officer, the delegation's `requested_by`, D67); a pending one lapses after
 * 7 days. Each step is audited; the holder is told on confirmation (L241.2).
 */
final class Confirmations
{
    public const SEAT = 'assistant_seat';

    public const DELEGATION = 'delegation';

    public const LAPSE_DAYS = 7;

    public static function lapsesAt(): CarbonImmutable
    {
        return CarbonImmutable::now()->addDays(self::LAPSE_DAYS);
    }

    /**
     * What waits for the officer's answer, newest first. A read writes nothing (L265.9): a pending
     * row past its 7 days, or a delegation past its last day, is left out here and lapsed by the
     * hourly command or the answer routes.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function waitingFor(User $officer): Collection
    {
        $now = now();
        $today = ConferenceClock::today($officer->conference_id);
        $seats = OfficerAssistant::query()->with(['assistant:id,name', 'preparedBy:id,name'])
            ->where('officer_user_id', $officer->id)->where('confirmation', OfficerAssistant::PENDING)
            ->where(fn ($q) => $q->whereNull('lapses_at')->orWhere('lapses_at', '>', $now))->get()
            ->map(fn (OfficerAssistant $s) => self::seatRow($s));
        $delegations = Delegation::query()->with(['user:id,name', 'grantedBy:id,name', 'form'])
            ->where('requested_by', $officer->id)->where('confirmation', Delegation::PENDING)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('lapses_at')->orWhere('lapses_at', '>', $now))
            ->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', $today))->get()
            ->map(fn (Delegation $d) => self::delegationRow($d));

        return $seats->concat($delegations)->sortByDesc(fn (array $r) => [$r['requested_at'], $r['kind'], $r['id']])->values();
    }

    /** @return array<string, mixed> */
    public static function confirmSeat(int $id, User $officer): array
    {
        self::lapse($officer->conference_id);
        $seat = DB::transaction(function () use ($id, $officer) {
            $seat = self::seatFor($id, $officer);
            $holder = self::eligibleHolder((int) $seat->assistant_user_id);
            $seat->forceFill(['confirmation' => OfficerAssistant::CONFIRMED, 'decided_at' => now()])->save();
            RoleChanges::grant($holder, Access::OFFICER_ASSISTANT, 'confirmation', $officer);
            AuditLogger::record('assistant.confirm', $seat->conference_id, $officer->id, 'user', $holder->id, ['assistant_seat_id' => $seat->id]);
            AccountControl::changed($seat->preparedBy, $holder, 'assistant_seated', null, ['confirmed_by' => $officer->id]);

            return $seat;
        });

        return self::seatRow($seat->fresh(['assistant:id,name', 'preparedBy:id,name']));
    }

    /** @return array<string, mixed> */
    public static function declineSeat(int $id, User $officer): array
    {
        self::lapse($officer->conference_id);
        $seat = DB::transaction(function () use ($id, $officer) {
            $seat = self::seatFor($id, $officer);
            $seat->forceFill(['confirmation' => OfficerAssistant::DECLINED, 'decided_at' => now()])->save();
            AuditLogger::record('assistant.decline', $seat->conference_id, $officer->id, 'user', $seat->assistant_user_id, ['assistant_seat_id' => $seat->id]);

            return $seat;
        });
        $seat = $seat->fresh(['assistant:id,name', 'preparedBy:id,name']);
        self::tellPreparer($seat->prepared_by, $seat->conference_id, 'confirmation_declined', self::SEAT, $seat->id, (string) $seat->assistant?->name, $officer);

        return self::seatRow($seat);
    }

    /** @return array<string, mixed> */
    public static function confirmDelegation(int $id, User $officer): array
    {
        self::lapse($officer->conference_id);
        $delegation = DB::transaction(function () use ($id, $officer) {
            $delegation = self::delegationFor($id, $officer);
            $holder = self::eligibleHolder((int) $delegation->user_id);
            $delegation->forceFill(['confirmation' => Delegation::CONFIRMED, 'decided_at' => now()])->save();
            RoleChanges::grant($holder, Access::DELEGATED_USER, 'confirmation', $officer);
            AuditLogger::record('delegation.confirm', $delegation->conference_id, $officer->id, 'user', $holder->id, ['delegation_id' => $delegation->id]);
            AccountControl::changed($delegation->grantedBy, $holder, 'delegation_granted', null, ['confirmed_by' => $officer->id]);

            return $delegation;
        });

        return self::delegationRow($delegation->fresh(['user:id,name', 'grantedBy:id,name', 'form']));
    }

    /** @return array<string, mixed> */
    public static function declineDelegation(int $id, User $officer): array
    {
        self::lapse($officer->conference_id);
        $delegation = DB::transaction(function () use ($id, $officer) {
            $delegation = self::delegationFor($id, $officer);
            $delegation->forceFill(['confirmation' => Delegation::DECLINED, 'decided_at' => now()])->save();
            AuditLogger::record('delegation.decline', $delegation->conference_id, $officer->id, 'user', $delegation->user_id, ['delegation_id' => $delegation->id]);

            return $delegation;
        });
        $delegation = $delegation->fresh(['user:id,name', 'grantedBy:id,name', 'form']);
        self::tellPreparer($delegation->granted_by, $delegation->conference_id, 'confirmation_declined', self::DELEGATION, $delegation->id, (string) $delegation->user?->name, $officer);

        return self::delegationRow($delegation);
    }

    /**
     * Marks every pending seat and delegation past `lapses_at` (and every pending delegation past
     * its last day, by the conference's date) `lapsed`, audited with no person, and tells whoever
     * prepared it. Every conference, or one. Run hourly (`confirmations:lapse`) and before an
     * answer is taken.
     */
    public static function lapse(?int $conferenceId = null): int
    {
        if ($conferenceId === null) {
            return (int) Conference::query()->pluck('id')->sum(fn ($id) => self::lapse((int) $id));
        }
        $count = 0;
        $now = now();
        $today = ConferenceClock::today($conferenceId);
        OfficerAssistant::withoutGlobalScope('conference')->with('assistant:id,name')
            ->where('conference_id', $conferenceId)
            ->where('confirmation', OfficerAssistant::PENDING)->whereNotNull('lapses_at')->where('lapses_at', '<=', $now)
            ->get()
            ->each(function (OfficerAssistant $seat) use (&$count) {
                $taken = OfficerAssistant::withoutGlobalScope('conference')->whereKey($seat->id)->where('confirmation', OfficerAssistant::PENDING)
                    ->update(['confirmation' => OfficerAssistant::LAPSED, 'decided_at' => now()]);
                if ($taken === 0) {
                    return;
                }
                AuditLogger::record('assistant.lapse', $seat->conference_id, null, 'user', $seat->assistant_user_id, ['assistant_seat_id' => $seat->id]);
                self::tellPreparer($seat->prepared_by, $seat->conference_id, 'confirmation_lapsed', self::SEAT, $seat->id, (string) $seat->assistant?->name);
                $count++;
            });
        Delegation::withoutGlobalScope('conference')->with('user:id,name')
            ->where('conference_id', $conferenceId)
            ->where('confirmation', Delegation::PENDING)->whereNull('revoked_at')
            ->where(fn ($q) => $q->where(fn ($w) => $w->whereNotNull('lapses_at')->where('lapses_at', '<=', $now))
                ->orWhere('expires_on', '<', $today))
            ->get()
            ->each(function (Delegation $delegation) use (&$count) {
                $taken = Delegation::withoutGlobalScope('conference')->whereKey($delegation->id)->where('confirmation', Delegation::PENDING)
                    ->update(['confirmation' => Delegation::LAPSED, 'decided_at' => now()]);
                if ($taken === 0) {
                    return;
                }
                AuditLogger::record('delegation.lapse', $delegation->conference_id, null, 'user', $delegation->user_id, ['delegation_id' => $delegation->id]);
                self::tellPreparer($delegation->granted_by, $delegation->conference_id, 'confirmation_lapsed', self::DELEGATION, $delegation->id, (string) $delegation->user?->name);
                $count++;
            });

        return $count;
    }

    /** @return array<string, mixed> the Confirmation of a seat */
    public static function seatRow(OfficerAssistant $seat): array
    {
        return self::row(self::SEAT, $seat, $seat->assistant, $seat->preparedBy) + [
            'seat' => ['permissions' => array_values($seat->permissions ?? Access::grants()[Access::OFFICER_ASSISTANT])],
            'delegation' => null,
        ];
    }

    /** @return array<string, mixed> the Confirmation of a delegation */
    public static function delegationRow(Delegation $delegation): array
    {
        $district = District::withTrashed()->find($delegation->scope_id);
        $form = $delegation->form;

        return self::row(self::DELEGATION, $delegation, $delegation->user, $delegation->grantedBy) + [
            'seat' => null,
            'delegation' => [
                'district' => $district ? ['id' => $district->id, 'name' => $district->name] : null,
                'form' => $form instanceof Form ? ['key' => $form->key, 'display_name' => $form->displayName()] : null,
                'expires_on' => $delegation->expires_on?->toDateString(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function row(string $kind, Model $row, ?User $holder, ?User $preparer): array
    {
        return [
            'kind' => $kind,
            'id' => $row->getKey(),
            'status' => $row->getAttribute('confirmation'),
            'holder' => $holder ? ['id' => $holder->id, 'name' => $holder->name] : null,
            'prepared_by' => $preparer ? ['id' => $preparer->id, 'name' => $preparer->name] : null,
            'requested_at' => $row->getAttribute('created_at')?->toIso8601String(),
            'lapses_at' => $row->getAttribute('lapses_at')?->toIso8601String(),
            'decided_at' => $row->getAttribute('decided_at')?->toIso8601String(),
        ];
    }

    /** The seat named for this officer, locked; `404` for anyone else, `409 not_pending` once answered. */
    private static function seatFor(int $id, User $officer): OfficerAssistant
    {
        $seat = OfficerAssistant::query()->whereKey($id)->where('officer_user_id', $officer->id)->lockForUpdate()->first()
            ?? throw AppException::notFound();
        self::assertOfficer($officer);
        if ($seat->confirmation !== OfficerAssistant::PENDING) {
            throw AppException::conflict('not_pending', details: ['status' => $seat->confirmation]);
        }

        return $seat;
    }

    private static function delegationFor(int $id, User $officer): Delegation
    {
        $delegation = Delegation::query()->whereKey($id)->where('requested_by', $officer->id)->whereNull('revoked_at')->lockForUpdate()->first()
            ?? throw AppException::notFound();
        self::assertOfficer($officer);
        if ($delegation->confirmation !== Delegation::PENDING) {
            throw AppException::conflict('not_pending', details: ['status' => $delegation->confirmation]);
        }

        return $delegation;
    }

    private static function assertOfficer(User $officer): void
    {
        if (! $officer->hasAnyRole(Access::OFFICERS)) {
            throw AppException::forbidden();
        }
    }

    /** The holder, checked again when the officer confirms. */
    private static function eligibleHolder(int $userId): User
    {
        $holder = User::query()->findOrFail($userId);
        if (! $holder->isApproved()) {
            throw AppException::invalid('user_not_approved', 'user_id');
        }
        if ($holder->holdsAdminRole()) {
            throw AppException::invalid('it_admin_role_conflict', 'user_id');
        }

        return $holder;
    }

    private static function tellPreparer(?int $preparerId, int $conferenceId, string $type, string $kind, int $id, string $name, ?User $officer = null): void
    {
        if ($preparerId === null) {
            return;
        }
        NotificationService::notify([$preparerId], $conferenceId, $type, array_filter([
            'kind' => __("cuc.confirmation.kind.{$kind}"), 'name' => $name, 'officer' => $officer?->name,
        ], fn ($v) => $v !== null), ['kind' => $kind, 'id' => $id]);
    }
}
