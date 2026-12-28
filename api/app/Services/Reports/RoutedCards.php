<?php

namespace App\Services\Reports;

use App\Models\Department;
use App\Models\Form;
use App\Models\FormAudience;
use App\Models\Period;
use App\Models\User;
use App\Services\RecipientResolver;
use App\Services\ReportScope;
use App\Support\ConferenceClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * GET reports/routed (L224; API_CONTRACT.md "Phase 8"): one card per form each of the caller's units
 * receives (D27 recipient rows, whole report or sections, D74), as the routing settings say (rule 10).
 * Each card counts the latest started period of the form's cycle by the roster's rule (L230.1) and
 * lists the five latest sent reports the caller may open. An office that owns no published form is
 * marked so the app shows its "not ready yet" card (L224.2). Lateness is on screen only (D53).
 */
final class RoutedCards
{
    /** @return array{offices: list<array<string, mixed>>} */
    public static function build(User $user): array
    {
        return $user->withPostingMemo(fn () => self::run($user));
    }

    /** @return array{offices: list<array<string, mixed>>} */
    private static function run(User $user): array
    {
        $unitIds = $user->currentUnitIds();
        if ($unitIds->isEmpty()) {
            return ['offices' => []];
        }
        $units = Department::query()->whereIn('id', $unitIds)->orderBy('sort')->orderBy('name')->get(['id', 'key', 'name', 'kind', 'sort']);
        $forms = RosterAcrossForms::forms($user, []);
        $received = $forms->filter(fn (Form $f) => RecipientResolver::recipientUnitIds($f)->intersect($unitIds)->isNotEmpty())->values();
        $latest = Period::latestStartedByCycle($received->pluck('cycle'), ConferenceClock::today((int) $user->conference_id));
        $entries = collect(RosterAcrossForms::placedEntries($user, $received,
            fn (Form $form, string $cycle) => $cycle === $form->cycle && $latest->has($cycle) ? [$latest->get($cycle)] : []))
            ->groupBy(fn (array $p) => $p['form']->id);
        $latestReports = self::latestReports($user, $received->pluck('id'));

        $offices = [];
        foreach ($units as $unit) {
            $cards = $received
                ->filter(fn (Form $f) => RecipientResolver::recipientUnitIds($f)->contains($unit->id))
                ->sortBy(fn (Form $f) => [$f->displayName(), $f->id])
                ->map(function (Form $form) use ($unit, $latest, $entries, $latestReports) {
                    $period = $latest->get($form->cycle);

                    return [
                        'form' => ['key' => $form->key, 'title' => $form->name, 'display_name' => $form->displayName(), 'cycle' => $form->cycle],
                        'sections' => self::sectionsFor($form, (int) $unit->id),
                        'period' => $period ? ['id' => $period->id, 'label' => $period->label,
                            'due_on' => $form->dueOn($period)->toDateString(), 'ends_on' => $period->ends_on->toDateString()] : null,
                        'counts' => RosterAcrossForms::counts($entries->get($form->id, collect())->pluck('entry')),
                        'latest' => $latestReports[$form->id] ?? [],
                    ];
                })->values()->all();
            $offices[] = [
                'unit' => ['id' => $unit->id, 'key' => $unit->key, 'name' => $unit->name, 'kind' => $unit->kind],
                // L224.2: follows the data, so the card goes away when the office's form is published.
                'owns_published_form' => $forms->contains(fn (Form $f) => (int) $f->department_id === (int) $unit->id && $f->status === Form::STATUS_PUBLISHED),
                'cards' => $cards,
            ];
        }

        return ['offices' => $offices];
    }

    /** Null when the unit receives the whole report (or the form goes to its owner), else its sections (D74). */
    private static function sectionsFor(Form $form, int $unitId): ?array
    {
        $rows = RecipientResolver::rows($form)->where('relation', FormAudience::RECIPIENT)
            ->where('audience', FormAudience::AUDIENCE_UNIT)->filter(fn (FormAudience $r) => (int) $r->department_id === $unitId);
        if ($rows->isEmpty() || $rows->contains(fn (FormAudience $r) => $r->section_key === null)) {
            return null;
        }

        return $rows->pluck('section_key')->unique()->sort()->values()->all();
    }

    /**
     * The five latest sent reports of each form that the caller may open, newest first, in the
     * dashboard `latest` shape without `form`: one query, each form's five as one branch of a union.
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private static function latestReports(User $user, Collection $formIds): array
    {
        $branches = $formIds->map(fn ($formId) => ReportScope::submissionsQuery($user)
            ->where('submissions.status', 'submitted')
            ->where('submissions.form_id', $formId)
            ->join('periods', 'periods.id', '=', 'submissions.period_id')
            ->leftJoin('districts', 'districts.id', '=', 'submissions.district_id')
            ->leftJoin('churches', 'churches.id', '=', 'submissions.church_id')
            ->leftJoin('zones', 'zones.id', '=', DB::raw('coalesce(submissions.zone_id, districts.zone_id)'))
            ->orderByDesc('submissions.submitted_at')->orderByDesc('submissions.id')
            ->limit(5)
            ->select([
                'submissions.id', 'submissions.form_id', 'submissions.reference_no', 'submissions.subject_type', 'submissions.submitted_at', 'submissions.is_late',
                'submissions.district_id', 'submissions.church_id',
                'periods.id as period_id', 'periods.label as period_label', 'periods.ends_on as period_ends_on',
                'districts.name as district_name', 'churches.name as church_name',
                'zones.id as zone_id', 'zones.name as zone_name', 'zones.type as zone_type',
            ])->toBase())->values();
        if ($branches->isEmpty()) {
            return [];
        }
        $query = $branches->first();
        foreach ($branches->slice(1) as $branch) {
            $query->unionAll($branch);
        }

        $timezone = ConferenceClock::timezone((int) $user->conference_id);
        $out = [];
        $rows = $query->get()->sortBy([['submitted_at', 'desc'], ['id', 'desc']]);
        foreach ($rows as $r) {
            $out[(int) $r->form_id][] = [
                'id' => (int) $r->id,
                'reference_no' => $r->reference_no,
                'period' => ['id' => (int) $r->period_id, 'label' => $r->period_label, 'ends_on' => substr((string) $r->period_ends_on, 0, 10)],
                'subject' => match ($r->subject_type) {
                    'church' => ['type' => 'church', 'id' => (int) $r->church_id, 'name' => $r->church_name],
                    'zone' => ['type' => 'zone', 'id' => (int) $r->zone_id, 'name' => $r->zone_name],
                    default => ['type' => 'district', 'id' => (int) $r->district_id, 'name' => $r->district_name],
                },
                'zone' => $r->zone_id !== null ? ['id' => (int) $r->zone_id, 'name' => $r->zone_name, 'type' => $r->zone_type] : null,
                'submitted_at' => $r->submitted_at !== null
                    ? CarbonImmutable::parse((string) $r->submitted_at, 'UTC')->setTimezone($timezone)->toIso8601String() : null,
                // On screen only (D53).
                'display_status' => $r->is_late ? 'late' : 'submitted',
            ];
        }

        return $out;
    }
}
