<?php

namespace App\Services\Treasury;

use App\Exceptions\AppException;
use App\Models\Church;
use App\Models\ChurchLocalFund;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Support\ConferenceClock;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A church's own local funds (L304.2, P49): up to `treasury.local_columns_max` headings for the
 * blank `local_<slot>` cash-book columns. The treasurer proposes, the district's pastor approves.
 */
final class LocalFunds
{
    public static function max(int $conferenceId): int
    {
        return max(0, (int) Settings::instance()->get('treasury.local_columns_max', $conferenceId));
    }

    /** @return Collection<int, ChurchLocalFund> */
    public static function of(Church $church): Collection
    {
        return ChurchLocalFund::query()->with(['proposer:id,name', 'approver:id,name'])
            ->where('church_id', $church->id)->orderBy('slot')->orderByDesc('id')->get();
    }

    /**
     * The approved label of each slot on a date (a report's Sabbath): `[slot => label]`.
     *
     * @return array<int, string>
     */
    public static function labelsOn(int $churchId, string $date): array
    {
        return ChurchLocalFund::query()->where('church_id', $churchId)
            ->whereIn('status', [ChurchLocalFund::APPROVED, ChurchLocalFund::RETIRED])
            ->where(fn ($q) => $q->whereNull('from_date')->orWhere('from_date', '<=', $date))
            ->where(fn ($q) => $q->whereNull('to_date')->orWhere('to_date', '>=', $date))
            ->orderBy('id')->get(['slot', 'label'])
            ->mapWithKeys(fn (ChurchLocalFund $f) => [(int) $f->slot => (string) $f->label])->all();
    }

    public static function propose(User $actor, Church $church, string $label): ChurchLocalFund
    {
        self::treasurer($actor, $church);
        $label = self::label($label);

        return DB::transaction(function () use ($actor, $church, $label) {
            Church::query()->whereKey($church->id)->lockForUpdate()->first();
            $taken = ChurchLocalFund::query()->where('church_id', $church->id)
                ->whereIn('status', [ChurchLocalFund::PENDING, ChurchLocalFund::APPROVED])->pluck('slot')->map(fn ($s) => (int) $s)->all();
            $slot = null;
            for ($i = 1; $i <= self::max((int) $church->conference_id); $i++) {
                if (! in_array($i, $taken, true)) {
                    $slot = $i;
                    break;
                }
            }
            if ($slot === null) {
                throw AppException::conflict('local_columns_full');
            }
            $fund = ChurchLocalFund::query()->create([
                'conference_id' => $church->conference_id, 'church_id' => $church->id, 'slot' => $slot,
                'label' => $label, 'status' => ChurchLocalFund::PENDING, 'proposed_by' => $actor->id,
            ]);
            AuditLogger::record('local_fund.propose', $church->conference_id, $actor->id, 'church_local_fund', $fund->id, ['church_id' => $church->id, 'slot' => $slot]);
            NotificationService::notify(GiverMerges::pastors($church), $church->conference_id, 'local_fund_proposed',
                ['church' => $church->name, 'name' => $actor->name, 'label' => $label], ['church_id' => $church->id, 'local_fund_id' => $fund->id]);

            return $fund;
        });
    }

    public static function decide(User $actor, ChurchLocalFund $fund, bool $approve, ?string $note): ChurchLocalFund
    {
        $church = Church::query()->findOrFail($fund->church_id);
        if (! TreasuryAccess::isPastorOf($actor, $church)) {
            throw AppException::notFound();
        }

        return DB::transaction(function () use ($actor, $fund, $approve, $note, $church) {
            $locked = ChurchLocalFund::query()->lockForUpdate()->findOrFail($fund->id);
            if ($locked->status !== ChurchLocalFund::PENDING) {
                throw AppException::conflict('local_fund_decided');
            }
            $locked->forceFill([
                'status' => $approve ? ChurchLocalFund::APPROVED : ChurchLocalFund::REFUSED,
                'approved_by' => $actor->id, 'approved_at' => now(),
                'decision_note' => $note === null ? null : mb_substr(trim($note), 0, 500),
                'from_date' => $approve ? ConferenceClock::today() : null,
            ])->save();
            AuditLogger::record($approve ? 'local_fund.approve' : 'local_fund.refuse', $locked->conference_id, $actor->id, 'church_local_fund', $locked->id, ['church_id' => $locked->church_id, 'slot' => $locked->slot]);
            NotificationService::notify([$locked->proposed_by], $locked->conference_id, 'local_fund_decided', [
                'church' => $church->name, 'name' => $actor->name, 'label' => $locked->label,
                'decision' => __($approve ? 'cuc.treasury.decision_approved' : 'cuc.treasury.decision_refused'),
            ], ['church_id' => $locked->church_id, 'local_fund_id' => $locked->id]);

            return $locked;
        });
    }

    /** A new name goes back to `pending`: the approved one is retired from today, the new one waits. */
    public static function rename(User $actor, ChurchLocalFund $fund, string $label): ChurchLocalFund
    {
        $church = Church::query()->findOrFail($fund->church_id);
        self::treasurer($actor, $church);
        $label = self::label($label);

        return DB::transaction(function () use ($actor, $fund, $label, $church) {
            $locked = ChurchLocalFund::query()->lockForUpdate()->findOrFail($fund->id);
            if (! in_array($locked->status, [ChurchLocalFund::PENDING, ChurchLocalFund::APPROVED], true)) {
                throw AppException::conflict('local_fund_decided');
            }
            if ($locked->status === ChurchLocalFund::PENDING) {
                $locked->forceFill(['label' => $label])->save();
                $result = $locked;
            } else {
                $locked->forceFill(['status' => ChurchLocalFund::RETIRED, 'to_date' => CarbonImmutable::parse(ConferenceClock::today())->subDay()->toDateString()])->save();
                $result = ChurchLocalFund::query()->create([
                    'conference_id' => $locked->conference_id, 'church_id' => $locked->church_id, 'slot' => $locked->slot,
                    'label' => $label, 'status' => ChurchLocalFund::PENDING, 'proposed_by' => $actor->id,
                ]);
                NotificationService::notify(GiverMerges::pastors($church), $church->conference_id, 'local_fund_proposed',
                    ['church' => $church->name, 'name' => $actor->name, 'label' => $label], ['church_id' => $church->id, 'local_fund_id' => $result->id]);
            }
            AuditLogger::record('local_fund.rename', $locked->conference_id, $actor->id, 'church_local_fund', $result->id, ['church_id' => $locked->church_id, 'slot' => $locked->slot]);

            return $result;
        });
    }

    /** Frees the slot from the next week; past reports keep the label they printed with. */
    public static function retire(User $actor, ChurchLocalFund $fund): ChurchLocalFund
    {
        $church = Church::query()->findOrFail($fund->church_id);
        if (! TreasuryAccess::isTreasurerOf($actor, (int) $church->id) && ! TreasuryAccess::isPastorOf($actor, $church)) {
            throw AppException::notFound();
        }

        return DB::transaction(function () use ($actor, $fund) {
            $locked = ChurchLocalFund::query()->lockForUpdate()->findOrFail($fund->id);
            if (! in_array($locked->status, [ChurchLocalFund::PENDING, ChurchLocalFund::APPROVED], true)) {
                throw AppException::conflict('local_fund_decided');
            }
            $locked->forceFill(['status' => ChurchLocalFund::RETIRED, 'to_date' => ConferenceClock::today()])->save();
            AuditLogger::record('local_fund.retire', $locked->conference_id, $actor->id, 'church_local_fund', $locked->id, ['church_id' => $locked->church_id, 'slot' => $locked->slot]);

            return $locked;
        });
    }

    /** @return array<string, mixed> */
    public static function present(ChurchLocalFund $f): array
    {
        return [
            'id' => $f->id, 'slot' => (int) $f->slot, 'label' => $f->label, 'status' => $f->status,
            'proposed_by' => $f->proposer ? ['id' => $f->proposer->id, 'name' => $f->proposer->name] : null,
            'approved_by' => $f->approver ? ['id' => $f->approver->id, 'name' => $f->approver->name] : null,
            'approved_at' => $f->approved_at?->toIso8601String(),
            'from_date' => $f->from_date?->toDateString(), 'to_date' => $f->to_date?->toDateString(),
            'decision_note' => $f->decision_note,
        ];
    }

    private static function treasurer(User $actor, Church $church): void
    {
        if (! TreasuryAccess::isTreasurerOf($actor, (int) $church->id)) {
            throw AppException::forbidden();
        }
    }

    private static function label(string $label): string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', $label));
        if (mb_strlen($label) < 2 || mb_strlen($label) > 60) {
            throw AppException::invalid('validation_failed', 'label');
        }

        return $label;
    }
}
