<?php

namespace App\Services\Reports;

use App\Models\District;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Services\MyFormsList;
use App\Services\RecipientResolver;
use App\Services\ReportScope;
use App\Services\Structure\StructureTimeline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * GET submissions/roster (L199; API_CONTRACT.md "Phase 7"): a department's reports across its forms
 * for one window, zone or station › district › form. Each entry is one form's period: sent, late,
 * not submitted (past due) or not due yet, the zone view's district status (L177) under this
 * endpoint's names. Drafts are never reports here; a returned report is marked `returned`.
 *
 * A fixed number of queries: the forms with their versions and audiences, the periods, the reports,
 * the districts and the zones, whatever the number of forms, districts or periods.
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
        $conferenceId = (int) $user->conference_id;
        $forms = self::forms($user, $filters);
        $periods = $forms->isEmpty() ? collect() : Period::query()
            ->whereIn('cycle', $forms->flatMap(fn (Form $f) => self::cyclesOf($f))->unique()->values())
            ->whereBetween('ends_on', [$window['from'], $window['to']])
            ->orderBy('starts_on')->orderBy('id')->get();

        // Every (form, period) the window counts, at the level of the version governing it.
        $pairs = [];
        foreach ($forms as $form) {
            $firstApplies = self::firstApplies($form);
            foreach (self::cyclesOf($form) as $cycle) {
                foreach ($periods->where('cycle', $cycle) as $period) {
                    if ($cycle !== $form->cycle && ! $form->appliesToPeriod($period)) {
                        continue;
                    }
                    $level = $form->subjectLevelFor($period);
                    if (! in_array($level, ['district', 'zone'], true)) {
                        continue;
                    }
                    $on = $period->starts_on->toDateString();
                    $open = $form->isOpenFor($period) && ($firstApplies === null || $period->ends_on->toDateString() >= $firstApplies);
                    $pairs[] = [
                        'form' => $form, 'period' => $period, 'zone_level' => $level === 'zone', 'open' => $open, 'on' => $on,
                        'subjects' => $level === 'zone' ? ReportScope::rosterZoneIds($user, $form, $on) : ReportScope::rosterDistrictIds($user, $form, $on),
                    ];
                }
            }
        }

        // The reports the caller may open, one query; a subject's report is its sent one, else its returned one, else (a filler's) draft.
        $reports = $pairs === [] ? collect() : ReportScope::submissionsQuery($user)
            ->whereIn('submissions.form_id', collect($pairs)->map(fn ($p) => $p['form']->id)->unique()->values())
            ->whereIn('submissions.period_id', collect($pairs)->map(fn ($p) => $p['period']->id)->unique()->values())
            ->whereIn('submissions.subject_type', ['district', 'zone'])
            ->get(['submissions.id', 'form_id', 'period_id', 'subject_type', 'district_id', 'zone_id', 'status', 'is_late'])
            ->groupBy(fn (Submission $s) => $s->form_id.'|'.$s->period_id.'|'.$s->subject_type.'|'.($s->subject_type === 'zone' ? $s->zone_id : $s->district_id))
            ->map(fn (Collection $c) => $c->sortByDesc(fn (Submission $s) => match ($s->status) {
                'submitted' => 2, 'returned' => 1, default => 0,
            })->first());

        $zoneTree = [];
        $districtZone = [];
        $countedForms = [];
        foreach ($pairs as $pair) {
            /** @var Form $form */
            $form = $pair['form'];
            /** @var Period $period */
            $period = $pair['period'];
            $type = $pair['zone_level'] ? 'zone' : 'district';
            $pastDue = $form->pastDue($period);
            $due = $form->dueOn($period)->toDateString();
            foreach ($pair['subjects'] as $subjectId) {
                $zoneId = $pair['zone_level'] ? $subjectId : StructureTimeline::zoneOf($subjectId, $pair['on'], $conferenceId);
                if ($zoneId === null || ($zone !== null && (int) $zoneId !== (int) $zone->id)) {
                    continue;
                }
                $report = $reports->get($form->id.'|'.$period->id.'|'.$type.'|'.$subjectId);
                if ($report === null && ! $pair['open']) {
                    continue;
                }
                $sent = $report?->status === 'submitted';
                $status = $sent ? ($report->is_late ? 'late' : 'sent') : ($pastDue ? 'not_submitted' : 'not_due');
                $entry = [
                    'form' => ['key' => $form->key, 'title' => $form->name],
                    'period' => ['id' => $period->id, 'label' => $period->label, 'due_on' => $due, 'ends_on' => $period->ends_on->toDateString()],
                    'status' => $status,
                    'returned' => $report?->status === 'returned',
                    'submission_id' => $report?->id,
                    '_sort' => [$form->name, $period->starts_on->toDateString(), $period->id],
                ];
                $countedForms[$form->id] = $form;
                if ($pair['zone_level']) {
                    $zoneTree[$zoneId]['forms'][] = $entry;
                } else {
                    $zoneTree[$zoneId]['districts'][$subjectId][] = $entry;
                    $districtZone[$subjectId] = $zoneId;
                }
            }
        }

        $zones = Zone::query()->whereIn('id', array_keys($zoneTree))->orderBy('sort')->orderBy('id')->get(['id', 'code', 'name', 'type', 'sort']);
        $names = District::query()->whereIn('id', array_keys($districtZone))->pluck('name', 'id');
        $keep = fn (array $e) => $statuses === [] || in_array($e['status'], $statuses, true);
        $zero = fn () => ['expected' => 0, 'sent' => 0, 'late' => 0, 'not_submitted' => 0, 'not_due' => 0];
        $count = function (array $entries) use ($zero): array {
            $c = $zero();
            foreach ($entries as $e) {
                $c['expected']++;
                $c[$e['status']]++;
            }

            return $c;
        };
        $tidy = function (array $entries) use ($keep): array {
            usort($entries, fn ($a, $b) => $a['_sort'] <=> $b['_sort']);

            return array_values(array_map(fn ($e) => array_diff_key($e, ['_sort' => 1]), array_filter($entries, $keep)));
        };

        $totals = $zero();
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
                $districts[] = ['id' => (int) $districtId, 'name' => (string) ($names[$districtId] ?? ''), 'counts' => $count($entries), 'forms' => $shown];
            }
            usort($districts, fn ($a, $b) => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);
            $counts = $count($all);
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
            ->map(fn (Form $f) => ['key' => $f->key, 'title' => $f->name, 'cycle' => $f->cycle, 'department' => MyFormsList::departmentOf($f->department)])
            ->all();

        return ['window' => $window, 'forms' => $formList, 'zones' => $out, 'totals' => $totals];
    }

    /** The readable forms of `unit=mine` and `department=` (both when both are given). */
    private static function forms(User $user, array $filters): Collection
    {
        $query = Form::query()->readable()->with(['department', 'audiences'])->orderBy('id');
        if (($filters['unit'] ?? null) === 'mine') {
            $mine = RecipientResolver::visibleFormIdsQuery($user);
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

    /**
     * The day the form's first version applies from, or null when it has always applied (L201: a
     * version with no `applies_from`).
     */
    private static function firstApplies(Form $form): ?string
    {
        $versions = $form->versions->whereNotNull('published_at');
        if ($versions->isEmpty() || $versions->contains(fn (FormVersion $v) => $v->applies_from === null)) {
            return null;
        }

        return $versions->map(fn (FormVersion $v) => $v->applies_from->toDateString())->min();
    }
}
