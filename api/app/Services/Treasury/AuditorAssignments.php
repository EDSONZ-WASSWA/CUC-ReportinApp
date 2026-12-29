<?php

namespace App\Services\Treasury;

use App\Exceptions\AppException;
use App\Models\AuditorAssignment;
use App\Models\Church;
use App\Models\District;
use App\Models\User;
use App\Services\Accounts\AccountControl;
use App\Services\Accounts\Confirmations;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Support\Access;
use App\Support\ConferenceClock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Church auditors' assignments (L310.2, D51). An assignment the IT admin prepares is `pending` and
 * grants nothing until the Executive Treasurer (whoever holds the office) confirms it; it lapses
 * after 7 days (L265.10, as officer seats, L265.2). One the Executive Treasurer makes takes effect
 * at once. Names of people and places only: no giving is read here.
 */
final class AuditorAssignments
{
    public const KIND = 'auditor_assignment';

    public static function assign(User $actor, array $data): AuditorAssignment
    {
        $auditor = User::query()->findOrFail((int) $data['user_id']);
        if (! $auditor->hasRole(Access::CHURCH_AUDITOR) || ! $auditor->isApproved()) {
            throw AppException::invalid('not_an_auditor', 'user_id');
        }
        $church = isset($data['church_id']) ? Church::query()->findOrFail((int) $data['church_id']) : null;
        $district = $church === null ? District::query()->findOrFail((int) $data['district_id']) : null;
        $byTreasurer = $actor->hasRole(Access::EXECUTIVE_TREASURER);

        return DB::transaction(function () use ($actor, $auditor, $church, $district, $data, $byTreasurer) {
            User::query()->whereKey($auditor->id)->lockForUpdate()->first();
            $starts = (string) $data['starts_on'];
            $ends = $data['ends_on'] ?? null;
            $overlap = AuditorAssignment::query()->where('user_id', $auditor->id)
                ->when($church, fn ($q) => $q->where('church_id', $church->id), fn ($q) => $q->where('district_id', $district->id))
                ->whereNull('declined_at')->whereNull('lapsed_at')->notCancelled()
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $starts))
                ->when($ends !== null, fn ($q) => $q->where('starts_on', '<=', $ends))
                ->exists();
            if ($overlap) {
                throw AppException::conflict('assignment_overlaps');
            }
            $assignment = AuditorAssignment::query()->create([
                'conference_id' => $auditor->conference_id, 'user_id' => $auditor->id,
                'church_id' => $church?->id, 'district_id' => $district?->id,
                'starts_on' => $starts, 'ends_on' => $ends, 'assigned_by' => $actor->id,
                'lapses_at' => $byTreasurer ? null : Confirmations::lapsesAt(),
                'confirmed_at' => $byTreasurer ? now() : null, 'confirmed_by' => $byTreasurer ? $actor->id : null,
            ]);
            AuditLogger::record('auditor.assign', $assignment->conference_id, $actor->id, 'user', $auditor->id, array_filter([
                'auditor_assignment_id' => $assignment->id, 'church_id' => $church?->id, 'district_id' => $district?->id,
                'pending' => $byTreasurer ? null : true,
            ], fn ($v) => $v !== null));
            $place = $church?->name ?? $district?->name;
            if ($byTreasurer) {
                self::tellAuditor($assignment, (string) $place);
            } else {
                NotificationService::notify(self::treasurers((int) $assignment->conference_id), $assignment->conference_id, 'auditor_assignment_waiting',
                    ['name' => $actor->name, 'auditor' => $auditor->name, 'place' => $place], ['auditor_assignment_id' => $assignment->id]);
            }

            return $assignment;
        });
    }

    public static function confirm(int $id, User $treasurer): AuditorAssignment
    {
        self::lapse((int) $treasurer->conference_id);
        $assignment = DB::transaction(function () use ($id, $treasurer) {
            $assignment = self::pendingFor($id, $treasurer);
            $auditor = User::query()->findOrFail($assignment->user_id);
            if (! $auditor->hasRole(Access::CHURCH_AUDITOR) || ! $auditor->isApproved()) {
                throw AppException::invalid('not_an_auditor', 'user_id');
            }
            $assignment->forceFill(['confirmed_at' => now(), 'confirmed_by' => $treasurer->id])->save();
            AuditLogger::record('auditor.confirm', $assignment->conference_id, $treasurer->id, 'user', $auditor->id, ['auditor_assignment_id' => $assignment->id]);
            // The officers' feed (L241.2): the IT admin prepared it, the Executive Treasurer confirmed it.
            // L315.5.4: the auditor gets one notice (auditor_assigned below), not the feed's as well.
            AccountControl::changed($assignment->assigner, $auditor, 'auditor_assigned', null, ['confirmed_by' => $treasurer->id, 'auditor_assignment_id' => $assignment->id], tellAccount: false);

            return $assignment;
        });
        $assignment = $assignment->fresh(['auditor:id,name', 'church', 'district', 'assigner:id,name', 'confirmer:id,name']);
        self::tellAuditor($assignment, (string) ($assignment->church?->name ?? $assignment->district?->name));

        return $assignment;
    }

    public static function decline(int $id, User $treasurer): AuditorAssignment
    {
        self::lapse((int) $treasurer->conference_id);
        $assignment = DB::transaction(function () use ($id, $treasurer) {
            $assignment = self::pendingFor($id, $treasurer);
            $assignment->forceFill(['declined_at' => now()])->save();
            AuditLogger::record('auditor.decline', $assignment->conference_id, $treasurer->id, 'user', $assignment->user_id, ['auditor_assignment_id' => $assignment->id]);

            return $assignment;
        });
        $assignment = $assignment->fresh(['auditor:id,name', 'church', 'district', 'assigner:id,name', 'confirmer:id,name']);
        NotificationService::notify([$assignment->assigned_by], $assignment->conference_id, 'confirmation_declined', [
            'kind' => __('cuc.confirmation.kind.'.self::KIND), 'name' => (string) $assignment->auditor?->name, 'officer' => $treasurer->name,
        ], ['kind' => self::KIND, 'id' => $assignment->id]);

        return $assignment;
    }

    /** Pending assignments past `lapses_at` lapse, audited with no person; the preparer is told. */
    public static function lapse(?int $conferenceId = null): int
    {
        $count = 0;
        AuditorAssignment::withoutGlobalScope('conference')->with('auditor:id,name')
            ->when($conferenceId !== null, fn ($q) => $q->where('conference_id', $conferenceId))
            ->whereNull('confirmed_at')->whereNull('declined_at')->whereNull('lapsed_at')->notCancelled()
            ->whereNotNull('lapses_at')->where('lapses_at', '<=', now())
            ->get()
            ->each(function (AuditorAssignment $a) use (&$count) {
                $taken = AuditorAssignment::withoutGlobalScope('conference')->whereKey($a->id)
                    ->whereNull('confirmed_at')->whereNull('declined_at')->whereNull('lapsed_at')->update(['lapsed_at' => now()]);
                if ($taken === 0) {
                    return;
                }
                AuditLogger::record('auditor.lapse', $a->conference_id, null, 'user', $a->user_id, ['auditor_assignment_id' => $a->id]);
                NotificationService::notify([$a->assigned_by], $a->conference_id, 'confirmation_lapsed', [
                    'kind' => __('cuc.confirmation.kind.'.self::KIND), 'name' => (string) $a->auditor?->name,
                ], ['kind' => self::KIND, 'id' => $a->id]);
                $count++;
            });

        return $count;
    }

    /**
     * L315.1 (D2): ending only shortens an assignment, to a day no later than its end and no earlier
     * than today or its start. A longer one is a new assignment, which waits for the Executive
     * Treasurer when the IT admin makes it. A declined, lapsed or cancelled assignment is closed.
     * L319.5: before its start, the day before the start cancels it; the IT admin who made a
     * pending one may withdraw it so whatever the date, as it never took effect.
     */
    public static function end(User $actor, int $id, string $endsOn): AuditorAssignment
    {
        self::lapse((int) $actor->conference_id);

        return DB::transaction(function () use ($actor, $id, $endsOn) {
            $assignment = AuditorAssignment::query()->whereKey($id)->lockForUpdate()->first() ?? throw AppException::notFound();
            $status = $assignment->confirmation();
            if (in_array($status, [AuditorAssignment::DECLINED, AuditorAssignment::LAPSED, AuditorAssignment::CANCELLED], true)) {
                throw AppException::conflict('assignment_closed', details: ['status' => $status]);
            }
            $current = $assignment->ends_on?->toDateString();
            $startsOn = $assignment->starts_on->toDateString();
            $today = ConferenceClock::today((int) $assignment->conference_id);
            $cancel = $endsOn === $assignment->starts_on->copy()->subDay()->toDateString()
                && ($today < $startsOn || ($status === AuditorAssignment::PENDING && (int) $assignment->assigned_by === (int) $actor->id));
            if ($cancel) {
                $assignment->forceFill(['ends_on' => $endsOn, 'ended_by' => $actor->id])->save();
                AuditLogger::record('auditor.cancel', $assignment->conference_id, $actor->id, 'user', $assignment->user_id, [
                    'auditor_assignment_id' => $assignment->id, 'from' => $current, 'to' => $endsOn, 'pending' => $status === AuditorAssignment::PENDING,
                ]);

                return $assignment;
            }
            $floor = max($today, $startsOn);
            if ($endsOn < $floor || ($current !== null && $endsOn > $current)) {
                throw AppException::invalid('validation_failed', 'ends_on');
            }
            $assignment->forceFill(['ends_on' => $endsOn, 'ended_by' => $actor->id])->save();
            AuditLogger::record('auditor.end', $assignment->conference_id, $actor->id, 'user', $assignment->user_id, [
                'auditor_assignment_id' => $assignment->id, 'from' => $current, 'to' => $endsOn,
            ]);

            return $assignment;
        });
    }

    public static function list(array $filters): Collection
    {
        $today = ConferenceClock::today();

        return AuditorAssignment::query()->with(['auditor:id,name', 'church', 'district', 'assigner:id,name', 'confirmer:id,name', 'ender:id,name'])
            ->when(isset($filters['user']), fn ($q) => $q->where('user_id', (int) $filters['user']))
            ->when(isset($filters['church']), fn ($q) => $q->where('church_id', (int) $filters['church']))
            ->when(isset($filters['district']), fn ($q) => $q->where('district_id', (int) $filters['district']))
            ->when(isset($filters['status']), fn ($q) => match ($filters['status']) {
                AuditorAssignment::PENDING => $q->whereNull('confirmed_at')->whereNull('declined_at')->whereNull('lapsed_at')->notCancelled(),
                AuditorAssignment::CONFIRMED => $q->whereNotNull('confirmed_at')->notCancelled(),
                AuditorAssignment::DECLINED => $q->whereNotNull('declined_at')->notCancelled(),
                AuditorAssignment::CANCELLED => $q->whereNotNull('ends_on')->whereColumn('ends_on', '<', 'starts_on'),
                default => $q->whereNotNull('lapsed_at')->notCancelled(),
            })
            ->when(! empty($filters['active']), fn ($q) => $q->whereNotNull('confirmed_at')->where('starts_on', '<=', $today)
                ->where(fn ($w) => $w->whereNull('ends_on')->orWhere('ends_on', '>=', $today)))
            ->latest('id')->limit(500)->get();
    }

    /** @return array<string, mixed> */
    public static function present(AuditorAssignment $a): array
    {
        $person = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name] : null;

        return [
            'id' => $a->id,
            'auditor' => $person($a->auditor),
            'church' => $a->church ? ['id' => $a->church->id, 'name' => $a->church->name] : null,
            'district' => $a->district ? ['id' => $a->district->id, 'name' => $a->district->name] : null,
            'starts_on' => $a->starts_on?->toDateString(),
            'ends_on' => $a->ends_on?->toDateString(),
            'status' => $a->confirmation(),
            'assigned_by' => $person($a->assigner),
            'confirmed_by' => $person($a->confirmer),
            'confirmed_at' => $a->confirmed_at?->toIso8601String(),
            'lapses_at' => $a->lapses_at?->toIso8601String(),
            'declined_at' => $a->declined_at?->toIso8601String(),
            'lapsed_at' => $a->lapsed_at?->toIso8601String(),
            'ended_by' => $person($a->relationLoaded('ender') ? $a->ender : null),
        ];
    }

    /** The holders of the Executive Treasurer's role today. */
    public static function treasurers(int $conferenceId): Collection
    {
        return User::query()->where('conference_id', $conferenceId)->where('status', 'approved')
            ->role(Access::EXECUTIVE_TREASURER)->get(['id']);
    }

    /** The pending assignment, locked; `403` for anyone but the Executive Treasurer, `409 not_pending` once answered. */
    private static function pendingFor(int $id, User $treasurer): AuditorAssignment
    {
        if (! $treasurer->hasRole(Access::EXECUTIVE_TREASURER)) {
            throw AppException::forbidden();
        }
        $assignment = AuditorAssignment::query()->with('assigner')->whereKey($id)->lockForUpdate()->first() ?? throw AppException::notFound();
        if ($assignment->confirmation() !== AuditorAssignment::PENDING) {
            throw AppException::conflict('not_pending', details: ['status' => $assignment->confirmation()]);
        }

        return $assignment;
    }

    private static function tellAuditor(AuditorAssignment $a, string $place): void
    {
        NotificationService::notify([$a->user_id], $a->conference_id, 'auditor_assigned',
            ['place' => $place, 'from' => $a->starts_on?->format('j M Y')], ['auditor_assignment_id' => $a->id]);
    }
}
