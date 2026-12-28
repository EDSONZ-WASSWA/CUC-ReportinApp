<?php

namespace App\Services\Reports;

use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\PeriodWaiver;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Services\MyFormsList;
use App\Services\RecipientResolver;
use App\Services\ReportScope;
use App\Services\Structure\StructureTimeline;
use App\Support\ConferenceClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * GET submissions/roster (L199, L225; API_CONTRACT.md "Phase 7" and "Phase 8"): a department's or an
 * officer's reports across forms for one window, zone or station › district › form. Each entry is one
 * form's period: sent, late, not submitted (past due) or not due yet, the zone view's district status
 * (L177) under this endpoint's names. Drafts are never reports here; a returned report is marked
 * `returned`. A waived entry (D64, L230.1) keeps its status, carries its waiver and is counted apart.
 *
 * A fixed number of queries: the forms with their versions and audiences, the periods, the reports,
 * the waivers, the districts and the zones, whatever the number of forms, districts or periods.
 */
final class RosterAcrossForms
{
    public const STATUSES = ['sent', 'late', 'not_submitted', 'not_due'];

    /**
     * @param  array{unit?: ?string, department?: ?string}  $filters
     * @param  array{kind: string, from: string, to: string, label: string}  $window
     * @param  list<string>  $statuses  the entry statuses kept (empty: all)
     * @return array<string, mixed>
     */
    public static function build(User $user, array $filters, array $window, ?Zone $zone, array $statuses): array
    {
        return $user->withPostingMemo(fn () => self::run($user, $filters, $window, $zone, $statuses));
    }

    /** @return array<string, mixed> */
    private static function run(User $user, array $filters, array $window, ?Zone $zone, array $statuses): array
    {
        $forms = self::forms($user, $filters);
        $periods = $forms->isEmpty() ? collect() : Period::query()
            ->whereIn('cycle', $forms->flatMap(fn (Form $f) => self::cyclesOf($f))->unique()->values())
            ->whereBetween('ends_on', [$window['from'], $window['to']])
            ->orderBy('starts_on')->orderBy('id')->get();
        $placed = self::placedEntries($user, $forms, fn (Form $form, string $cycle) => $periods->where('cycle', $cycle), $zone);

        $zoneTree = [];
        $districtZone = [];
        $countedForms = [];
        foreach ($placed as ['form' => $form, 'zone' => $zoneId, 'district' => $districtId, 'entry' => $entry]) {
            $countedForms[$form->id] = $form;
            if ($districtId === null) {
                $zoneTree[$zoneId]['forms'][] = $entry;
            } else {
                $zoneTree[$zoneId]['districts'][$districtId][] = $entry;
                $districtZone[$districtId] = $zoneId;
            }
        }

        $zones = Zone::query()->whereIn('id', array_keys($zoneTree))->orderBy('sort')->orderBy('id')->get(['id', 'code', 'name', 'type', 'sort']);
        $names = District::query()->whereIn('id', array_keys($districtZone))->pluck('name', 'id');
        $keep = fn (array $e) => $statuses === [] || in_array($e['status'], $statuses, true);
        $tidy = function (array $entries) use ($keep): array {
            usort($entries, fn ($a, $b) => $a['_sort'] <=> $b['_sort']);

            return array_values(array_map(fn ($e) => array_diff_key($e, ['_sort' => 1]), array_filter($entries, $keep)));
        };

        $totals = self::zero();
        $out = [];
        foreach ($zones as $z) {
            $node = $zoneTree[$z->id];
            $districts = [];
            $all = $node['forms'] ?? [];
            foreach ($node['districts'] ?? [] as $districtId => $entries) {
                $all = [...$all, ...$entries];
                $shown = $tidy($entries);
                if ($shown === []) {
                    continue;
                }
                $districts[] = ['id' => (int) $districtId, 'name' => (string) ($names[$districtId] ?? ''), 'counts' => self::counts($entries), 'forms' => $shown];
            }
            usort($districts, fn ($a, $b) => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);
            $counts = self::counts($all);
            foreach ($counts as $k => $v) {
                $totals[$k] += $v;
            }
            $zoneForms = $tidy($node['forms'] ?? []);
            if ($districts === [] && $zoneForms === []) {
                continue;
            }
            $out[] = ['id' => $z->id, 'code' => $z->code, 'name' => $z->name, 'type' => $z->type,
                'counts' => $counts, 'forms' => $zoneForms, 'districts' => $districts];
        }

        $formList = collect($countedForms)->sortBy(fn (Form $f) => [$f->department?->sort ?? PHP_INT_MAX, $f->name, $f->id])->values()
            ->map(fn (Form $f) => ['id' => $f->id, 'key' => $f->key, 'title' => $f->name, 'display_name' => $f->displayName(), 'cycle' => $f->cycle, 'department' => MyFormsList::departmentOf($f->department)])
            ->all();

        return ['window' => $window, 'forms' => $formList, 'zones' => $out, 'totals' => $totals];
    }

    /**
     * Every entry the caller's roster holds for the forms and the periods $periodsOf gives (form,
     * cycle => periods), placed under its zone (and district) on the period's start (L17): one query
     * for the reports and one for the waivers. Shared by the roster and the routed cards (L224).
     *
     * @param  callable(Form, string): iterable<Period>  $periodsOf
     * @return list<array{form: Form, period: Period, zone: int, district: ?int, entry: array<string, mixed>}>
     */
    public static function placedEntries(User $user, Collection $forms, callable $periodsOf, ?Zone $zone = null): array
    {
        $conferenceId = (int) $user->conference_id;
        $timezone = ConferenceClock::timezone($conferenceId);

        // Every (form, period) counted, at the level of the version governing it.
        $pairs = [];
        foreach ($forms as $form) {
            foreach (self::cyclesOf($form) as $cycle) {
                foreach ($periodsOf($form, $cycle) as $period) {
                    if ($cycle !== $form->cycle && ! $form->appliesToPeriod($period)) {
                        continue;
                    }
                    $level = $form->subjectLevelFor($period);
                    if (! in_array($level, ['district', 'zone'], true)) {
                        continue;
                    }
                    $on = $period->starts_on->toDateString();
                    $open = $form->countsAsOpen($period); // L211.4: the Home's rule too
                    $pairs[] = [
                        'form' => $form, 'period' => $period, 'zone_level' => $level === 'zone', 'open' => $open, 'on' => $on,
                        'subjects' => $level === 'zone' ? ReportScope::rosterZoneIds($user, $form, $on) : ReportScope::rosterDistrictIds($user, $form, $on),
                    ];
                }
            }
        }
        if ($pairs === []) {
            return [];
        }
        $formIds = collect($pairs)->map(fn ($p) => $p['form']->id)->unique()->values();
        $periodIds = collect($pairs)->map(fn ($p) => $p['period']->id)->unique()->values();

        // The reports the caller may open, one query; a subject's report is its sent one, else its returned one, else (a filler's) draft.
        $reports = ReportScope::submissionsQuery($user)
            ->whereIn('submissions.form_id', $formIds)
            ->whereIn('submissions.period_id', $periodIds)
            ->whereIn('submissions.subject_type', ['district', 'zone'])
            ->get(['submissions.id', 'form_id', 'period_id', 'subject_type', 'district_id', 'zone_id', 'status', 'is_late'])
            ->groupBy(fn (Submission $s) => $s->form_id.'|'.$s->period_id.'|'.$s->subject_type.'|'.($s->subject_type === 'zone' ? $s->zone_id : $s->district_id))
            ->map(fn (Collection $c) => $c->sortByDesc(fn (Submission $s) => match ($s->status) {
                'submitted' => 2, 'returned' => 1, default => 0,
            })->first());
        // D64, L230.1: the waivers of these periods, one query, with who granted them.
        $waivers = PeriodWaiver::query()->with('granter:id,name')
            ->whereIn('form_id', $formIds)->whereIn('period_id', $periodIds)->whereIn('subject_type', ['district', 'zone'])
            ->get(['id', 'form_id', 'period_id', 'subject_type', 'district_id', 'zone_id', 'reason', 'granted_by', 'granted_at'])
            ->keyBy(fn (PeriodWaiver $w) => $w->form_id.'|'.$w->period_id.'|'.$w->subject_type.'|'.($w->subject_type === 'zone' ? $w->zone_id : $w->district_id));
        // L225.5, D64: a recipient of the form with reports.waive may waive and undo (directors too).
        $mayWaive = $user->hasPermissionTo('reports.waive');
        $canWaive = [];

        $out = [];
        foreach ($pairs as $pair) {
            /** @var Form $form */
            $form = $pair['form'];
            /** @var Period $period */
            $period = $pair['period'];
            $type = $pair['zone_level'] ? 'zone' : 'district';
            $pastDue = $form->pastDue($period);
            $due = $form->dueOn($period)->toDateString();
            $canWaive[$form->id] ??= $mayWaive && RecipientResolver::isRecipient($user, $form);
            foreach ($pair['subjects'] as $subjectId) {
                $zoneId = $pair['zone_level'] ? $subjectId : StructureTimeline::zoneOf($subjectId, $pair['on'], $conferenceId);
                if ($zoneId === null || ($zone !== null && (int) $zoneId !== (int) $zone->id)) {
                    continue;
                }
                $key = $form->id.'|'.$period->id.'|'.$type.'|'.$subjectId;
                $report = $reports->get($key);
                if ($report === null && ! $pair['open']) {
                    continue;
                }
                $sent = $report?->status === 'submitted';
                $status = $sent ? ($report->is_late ? 'late' : 'sent') : ($pastDue ? 'not_submitted' : 'not_due');
                $waiver = $sent ? null : $waivers->get($key);
                $out[] = [
                    'form' => $form,
                    'period' => $period,
                    'zone' => (int) $zoneId,
                    'district' => $pair['zone_level'] ? null : (int) $subjectId,
                    'entry' => [
                        'form' => ['id' => $form->id, 'key' => $form->key, 'title' => $form->name, 'display_name' => $form->displayName()],
                        'period' => ['id' => $period->id, 'label' => $period->label, 'due_on' => $due, 'ends_on' => $period->ends_on->toDateString()],
                        'status' => $status,
                        'returned' => $report?->status === 'returned',
                        'submission_id' => $report?->id,
                        'waiver' => $waiver === null ? null : [
                            'id' => $waiver->id,
                            'reason' => $waiver->reason,
                            'by' => $waiver->granter ? ['id' => $waiver->granter->id, 'name' => $waiver->granter->name] : null,
                            'at' => $waiver->granted_at?->copy()->setTimezone($timezone)->toIso8601String(),
                        ],
                        // Waive an unwaived entry past due or not yet due (L235.5: a waiver known in
                        // advance stops the reminders), or undo the waiver of a waived one (L230.2).
                        'can_waive' => $canWaive[$form->id] && ($waiver !== null || in_array($status, ['not_submitted', 'not_due'], true)),
                        '_sort' => [$form->name, $period->starts_on->toDateString(), $period->id],
                    ],
                ];
            }
        }

        return $out;
    }

    /**
     * The roster's counts of a list of entries (L230.1): a waived entry only in `waived`, every
     * other one in `expected` and its status; `returned` the unsent, unwaived ones back with the filler.
     *
     * @param  iterable<array<string, mixed>>  $entries
     * @return array{expected: int, sent: int, late: int, not_submitted: int, not_due: int, waived: int, returned: int}
     */
    public static function counts(iterable $entries): array
    {
        $c = self::zero();
        foreach ($entries as $e) {
            if ($e['waiver'] !== null) {
                $c['waived']++;

                continue;
            }
            $c['expected']++;
            $c[$e['status']]++;
            if ($e['returned']) {
                $c['returned']++;
            }
        }

        return $c;
    }

    /** @return array{expected: int, sent: int, late: int, not_submitted: int, not_due: int, waived: int, returned: int} */
    private static function zero(): array
    {
        return ['expected' => 0, 'sent' => 0, 'late' => 0, 'not_submitted' => 0, 'not_due' => 0, 'waived' => 0, 'returned' => 0];
    }

    /**
     * The readable forms of `unit=mine`, `unit=received`, `department=` and `form=` (all that are
     * given, L231.8); with no unit and no department (officers only, L225.1), every readable form.
     */
    public static function forms(User $user, array $filters): Collection
    {
        $query = Form::query()->readable()->with(['department', 'audiences'])->orderBy('id')
            ->when(! empty($filters['form']), fn (Builder $q) => $q->where('key', $filters['form']));
        if (in_array($filters['unit'] ?? null, ['mine', 'received'], true)) {
            $mine = RecipientResolver::unitFormIdsQuery($user, (string) $filters['unit']);
            if ($mine === null) {
                return collect();
            }
            $query->whereIn('id', $mine);
        }
        if (! empty($filters['department'])) {
            $query->where(fn (Builder $f) => $filters['department'] === 'officers'
                ? $f->where(fn (Builder $o) => $o->whereNull('department_id')->orWhereHas('department', fn (Builder $d) => $d->where('kind', 'office')))
                : $f->whereHas('department', fn (Builder $d) => $d->where('key', $filters['department'])->where('kind', 'department')));
        }

        return Form::withVersionShapes($query->get());
    }

    /** @return list<string> the cycles of the form: its row's, then its published versions' (D70) */
    private static function cyclesOf(Form $form): array
    {
        return collect([$form->cycle])->merge($form->versions->pluck('cycle'))->filter()->unique()->values()->all();
    }
}
