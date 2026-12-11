<?php

namespace App\Services;

use App\Models\DepartmentUser;
use App\Models\District;
use App\Models\Form;
use App\Models\Metric;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Role-shaped dashboard figures (build prompt section 11.2). Figures come only from the
 * metrics table — never the answers JSON — and compliance counts from the submissions table.
 */
final class DashboardService
{
    /** field_key + row_key the flattener writes for the figures dashboards quote. */
    private const MEMBERSHIP_FIELD = 'stats.6';

    private const BAPTISMS_FIELD = 'stats.4a';

    private const TITHE_RECEIVED_FIELD = 'tithe.total_received';

    private const STATS_FORM = 'secretary_stats_q';

    private const TITHE_FORM = 'church_tithe_q';

    /** @return array<string, mixed> */
    public static function build(User $user): array
    {
        $view = self::roleView($user);
        $districtIds = self::districtScope($user, $view);
        $zoneIds = self::zoneScope($user, $view);
        $forms = self::relevantForms($user, $view);

        return array_filter([
            'role_view' => $view,
            'period_summaries' => self::periodSummaries($forms, $districtIds, $zoneIds),
            'kpis' => self::kpis($districtIds),
            'membership_trend' => self::membershipTrend($districtIds),
            'districts' => in_array($view, ['zone', 'conference'], true)
                ? self::districtBreakdown($forms, $districtIds)
                : null,
            'peers' => $view === 'district' ? self::peers($user) : null,
        ], fn ($v) => $v !== null);
    }

    private static function roleView(User $user): string
    {
        if ($user->hasPermissionTo('reports.view.all')) {
            return 'conference';
        }
        if ($user->zoneLeaderships()->whereNull('ends_on')->exists()) {
            return 'zone';
        }
        if ($user->hasPermissionTo('reports.view.district')) {
            return 'district';
        }
        if ($user->hasPermissionTo('reports.view.owned_forms')) {
            return 'department';
        }

        return 'delegated';
    }

    /** Districts this user's view covers — the scope every metric and count runs over. */
    private static function districtScope(User $user, string $view): Collection
    {
        return match ($view) {
            'conference', 'department' => District::query()->where('status', 'active')->pluck('id'),
            'zone' => District::query()
                ->whereIn('zone_id', $user->zoneLeaderships()->whereNull('ends_on')->pluck('zone_id'))
                ->where('status', 'active')->pluck('id'),
            'district' => $user->postings()->where('status', 'active')->pluck('district_id'),
            'delegated' => self::delegatedDistrictIds($user),
            default => collect(),
        };
    }

    private static function zoneScope(User $user, string $view): Collection
    {
        return match ($view) {
            'conference', 'department' => \App\Models\Zone::query()->pluck('id'),
            'zone' => $user->zoneLeaderships()->whereNull('ends_on')->pluck('zone_id'),
            default => collect(),
        };
    }

    private static function delegatedDistrictIds(User $user): Collection
    {
        $ids = collect();
        foreach (ReportScope::activeDelegations($user) as $delegation) {
            if ($delegation->scope_type === 'district') {
                $ids->push($delegation->scope_id);
            } elseif ($delegation->scope_type === 'zone') {
                $ids = $ids->merge(District::query()->where('zone_id', $delegation->scope_id)->pluck('id'));
            } elseif ($delegation->scope_type === 'conference') {
                $ids = $ids->merge(District::query()->pluck('id'));
            }
        }

        return $ids->unique()->values();
    }

    /** Departmental dashboards cover only the forms their departments own. */
    private static function relevantForms(User $user, string $view): Collection
    {
        $forms = Form::query()->where('status', 'published')->get();
        if ($view === 'department') {
            $departmentIds = DepartmentUser::query()->where('user_id', $user->id)->pluck('department_id');
            $forms = $forms->whereIn('department_id', $departmentIds);
        }
        if ($view === 'delegated') {
            $formIds = ReportScope::activeDelegations($user)->pluck('form_id')->filter();
            $hasBlanket = ReportScope::activeDelegations($user)->contains(fn ($d) => $d->form_id === null);
            if (! $hasBlanket) {
                $forms = $forms->whereIn('id', $formIds);
            }
        }

        return $forms->values();
    }

    /**
     * One row per (form, its latest started period): how many subjects in scope owe a report,
     * how many are in, how many missed the date.
     */
    private static function periodSummaries(Collection $forms, Collection $districtIds, Collection $zoneIds): array
    {
        $rows = [];
        foreach ($forms as $form) {
            $period = Period::query()
                ->where('cycle', $form->cycle)
                ->where('starts_on', '<=', now()->toDateString())
                ->orderByDesc('year')->orderByDesc('number')
                ->first();
            if (! $period) {
                continue;
            }

            $isDistrict = $form->subject_level === 'district';
            $expected = $isDistrict ? $districtIds->count() : $zoneIds->count();
            if ($expected === 0) {
                continue;
            }

            $base = Submission::query()
                ->where('form_id', $form->id)
                ->where('period_id', $period->id)
                ->where('status', 'submitted');
            $base = $isDistrict
                ? $base->whereIn('district_id', $districtIds)
                : $base->whereIn('zone_id', $zoneIds);

            $submitted = (clone $base)->count();
            $late = (clone $base)->where('is_late', true)->count();
            $pastDue = $form->dueOn($period)->endOfDay()->isPast();

            $rows[] = [
                'form_key' => $form->key,
                'form_title' => $form->name,
                'period_label' => $period->label,
                'due_on' => $form->dueOn($period)->toDateString(),
                'expected' => $expected,
                'submitted' => $submitted,
                'late' => $late,
                'overdue' => $pastDue ? max(0, $expected - $submitted) : 0,
            ];
        }

        return $rows;
    }

    /** @return list<array{key: string, label: string, value: float, previous: float|null, unit: string|null}> */
    private static function kpis(Collection $districtIds): array
    {
        return [
            [
                'key' => 'membership',
                'label' => 'Church membership',
                'value' => self::statsTotal($districtIds, self::MEMBERSHIP_FIELD),
                'previous' => self::statsTotal($districtIds, self::MEMBERSHIP_FIELD, previousPeriod: true),
                'unit' => null,
            ],
            [
                'key' => 'baptisms_ytd',
                'label' => 'Baptisms this year',
                'value' => self::baptismsTotal($districtIds, (int) now()->year),
                'previous' => self::baptismsTotal($districtIds, (int) now()->year - 1),
                'unit' => null,
            ],
            [
                'key' => 'tithe_received_quarter',
                'label' => 'Tithe received this quarter',
                'value' => self::titheTotal($districtIds, self::currentQuarterPeriod()),
                'previous' => self::titheTotal($districtIds, self::previousQuarterPeriod()),
                'unit' => 'UGX',
            ],
        ];
    }

    /** Latest stats period's membership totals summed over the scope; optionally the period before. */
    private static function statsTotal(Collection $districtIds, string $fieldKey, bool $previousPeriod = false): ?float
    {
        $formId = Form::query()->where('key', self::STATS_FORM)->value('id');
        if (! $formId || $districtIds->isEmpty()) {
            return $previousPeriod ? null : 0.0;
        }

        $periodIds = Metric::query()
            ->where('form_id', $formId)->where('field_key', $fieldKey)->where('row_key', '_totals')
            ->whereIn('district_id', $districtIds)
            ->distinct()->orderByDesc('period_id')->limit($previousPeriod ? 2 : 1)
            ->pluck('period_id');
        $periodId = $previousPeriod ? $periodIds->get(1) : $periodIds->first();
        if (! $periodId) {
            return $previousPeriod ? null : 0.0;
        }

        return (float) Metric::query()
            ->where('form_id', $formId)->where('period_id', $periodId)
            ->where('field_key', $fieldKey)->where('row_key', '_totals')
            ->whereIn('district_id', $districtIds)
            ->sum('value_num');
    }

    /**
     * Membership totals for the last four stats periods with data, oldest first — the
     * aggregate series the dashboard's line chart draws (spec 7.8 dashboard charts).
     *
     * @return list<array{period_id: int, label: string, value: float}>
     */
    private static function membershipTrend(Collection $districtIds): array
    {
        $formId = Form::query()->where('key', self::STATS_FORM)->value('id');
        if (! $formId || $districtIds->isEmpty()) {
            return [];
        }

        $periodIds = Metric::query()
            ->where('form_id', $formId)->where('field_key', self::MEMBERSHIP_FIELD)->where('row_key', '_totals')
            ->whereIn('district_id', $districtIds)
            ->distinct()->orderByDesc('period_id')->limit(4)
            ->pluck('period_id');
        if ($periodIds->isEmpty()) {
            return [];
        }

        $sums = Metric::query()
            ->where('form_id', $formId)->whereIn('period_id', $periodIds)
            ->where('field_key', self::MEMBERSHIP_FIELD)->where('row_key', '_totals')
            ->whereIn('district_id', $districtIds)
            ->selectRaw('period_id, sum(value_num) as total')
            ->groupBy('period_id')
            ->pluck('total', 'period_id');

        return Period::query()
            ->whereIn('id', $periodIds)
            ->orderBy('year')->orderBy('number')
            ->get()
            ->map(fn (Period $p) => ['period_id' => $p->id, 'label' => $p->label, 'value' => (float) ($sums[$p->id] ?? 0)])
            ->values()
            ->all();
    }

    private static function baptismsTotal(Collection $districtIds, int $year): float
    {
        $formId = Form::query()->where('key', self::STATS_FORM)->value('id');
        if (! $formId || $districtIds->isEmpty()) {
            return 0.0;
        }

        return (float) Metric::query()
            ->where('form_id', $formId)
            ->where('field_key', self::BAPTISMS_FIELD)->where('row_key', '_totals')
            ->whereIn('district_id', $districtIds)
            ->whereHas('period', fn ($q) => $q->where('year', $year))
            ->sum('value_num');
    }

    private static function titheTotal(Collection $districtIds, ?Period $period): ?float
    {
        $formId = Form::query()->where('key', self::TITHE_FORM)->value('id');
        if (! $formId || ! $period || $districtIds->isEmpty()) {
            return null;
        }

        return (float) Metric::query()
            ->where('form_id', $formId)->where('period_id', $period->id)
            ->where('field_key', self::TITHE_RECEIVED_FIELD)->where('row_key', '_totals')
            ->whereIn('district_id', $districtIds)
            ->sum('value_num');
    }

    private static function currentQuarterPeriod(): ?Period
    {
        return Period::query()
            ->where('cycle', 'quarterly')
            ->where('starts_on', '<=', now()->toDateString())
            ->orderByDesc('year')->orderByDesc('number')
            ->first();
    }

    private static function previousQuarterPeriod(): ?Period
    {
        return Period::query()
            ->where('cycle', 'quarterly')
            ->where('starts_on', '<=', now()->toDateString())
            ->orderByDesc('year')->orderByDesc('number')
            ->skip(1)->first();
    }

    /** Per-district compliance across the current set of latest periods (zone/conference views). */
    private static function districtBreakdown(Collection $forms, Collection $districtIds): array
    {
        $latestPeriodIds = [];
        foreach ($forms->where('subject_level', 'district') as $form) {
            $period = Period::query()
                ->where('cycle', $form->cycle)
                ->where('starts_on', '<=', now()->toDateString())
                ->orderByDesc('year')->orderByDesc('number')
                ->first();
            if ($period) {
                $latestPeriodIds[] = [$form->id, $period->id, $form->dueOn($period)->endOfDay()->isPast()];
            }
        }
        if ($latestPeriodIds === []) {
            return [];
        }

        $submitted = Submission::query()
            ->where('status', 'submitted')
            ->whereIn('district_id', $districtIds)
            ->where(fn ($q) => collect($latestPeriodIds)->each(fn ($fp) => $q->orWhere(
                fn ($qq) => $qq->where('form_id', $fp[0])->where('period_id', $fp[1])
            )))
            ->selectRaw('district_id, count(*) as n')
            ->groupBy('district_id')
            ->pluck('n', 'district_id');

        $anyPastDue = collect($latestPeriodIds)->contains(fn ($fp) => $fp[2]);

        return District::query()
            ->whereIn('id', $districtIds)
            ->orderBy('name')
            ->get()
            ->map(fn (District $d) => [
                'id' => $d->id,
                'name' => $d->name,
                'submitted' => (int) ($submitted[$d->id] ?? 0),
                'expected' => count($latestPeriodIds),
                'overdue' => $anyPastDue ? count($latestPeriodIds) - (int) ($submitted[$d->id] ?? 0) : 0,
            ])
            ->values()
            ->all();
    }

    /** Headline membership of up to five sibling districts in the pastor's zone. */
    private static function peers(User $user): array
    {
        $posting = $user->postings()->where('status', 'active')->with('district')->first();
        if (! $posting) {
            return [];
        }
        $formId = Form::query()->where('key', self::STATS_FORM)->value('id');

        return District::query()
            ->where('zone_id', $posting->district->zone_id)
            ->whereKeyNot($posting->district_id)
            ->where('status', 'active')
            ->orderBy('name')
            ->limit(5)
            ->get()
            ->map(fn (District $d) => [
                'district' => $d->name,
                'membership' => $formId ? self::statsTotal(collect([$d->id]), self::MEMBERSHIP_FIELD) : 0.0,
            ])
            ->all();
    }
}
