<?php

namespace App\Services\Reports;

use App\Models\User;
use App\Services\ReportScope;
use App\Support\ConferenceClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The latest sent reports a caller may open, newest `submitted_at` first (L198, L224): the
 * department Home's `latest` and the routed cards' `latest` (D55: one query shape and one item
 * shape for both). Lateness is on screen only (D53): `display_status` never reaches a print.
 */
final class LatestReports
{
    /**
     * The $limit latest of any of the forms (ids or a subquery of ids), with `form` on each item.
     *
     * @param  Collection<int, int>|QueryBuilder|Builder  $formIds
     * @return list<array<string, mixed>>
     */
    public static function ofForms(User $user, mixed $formIds, int $limit = 5): array
    {
        $timezone = ConferenceClock::timezone((int) $user->conference_id);

        return self::query($user, $formIds, $limit)->get()
            ->map(fn (object $r) => self::item($r, $timezone, true))->values()->all();
    }

    /**
     * The $limit latest of each form, by form id, without `form`: one query, each form's reports
     * one branch of a union.
     *
     * @param  Collection<int, int>  $formIds
     * @return array<int, list<array<string, mixed>>>
     */
    public static function perForm(User $user, Collection $formIds, int $limit = 5): array
    {
        $branches = $formIds->values()->map(fn ($formId) => self::query($user, [(int) $formId], $limit));
        if ($branches->isEmpty()) {
            return [];
        }
        $query = $branches->first();
        foreach ($branches->slice(1) as $branch) {
            $query->unionAll($branch);
        }

        $timezone = ConferenceClock::timezone((int) $user->conference_id);
        $out = [];
        foreach ($query->get()->sortBy([['submitted_at', 'desc'], ['id', 'desc']]) as $r) {
            $out[(int) $r->form_id][] = self::item($r, $timezone, false);
        }

        return $out;
    }

    /** The sent reports of the forms the caller may open, newest first, $limit of them. */
    private static function query(User $user, mixed $formIds, int $limit): QueryBuilder
    {
        return ReportScope::submissionsQuery($user)
            ->where('submissions.status', 'submitted')
            ->whereIn('submissions.form_id', $formIds)
            ->join('forms', 'forms.id', '=', 'submissions.form_id')
            ->join('periods', 'periods.id', '=', 'submissions.period_id')
            ->leftJoin('districts', 'districts.id', '=', 'submissions.district_id')
            ->leftJoin('churches', 'churches.id', '=', 'submissions.church_id')
            ->leftJoin('zones', 'zones.id', '=', DB::raw('coalesce(submissions.zone_id, districts.zone_id)'))
            ->orderByDesc('submissions.submitted_at')->orderByDesc('submissions.id')
            ->limit($limit)
            ->select([
                'submissions.id', 'submissions.form_id', 'submissions.reference_no', 'submissions.subject_type', 'submissions.submitted_at', 'submissions.is_late',
                'submissions.district_id', 'submissions.church_id', 'forms.key as form_key', 'forms.name as form_name', 'forms.display_name as form_display_name',
                'periods.id as period_id', 'periods.label as period_label', 'periods.ends_on as period_ends_on',
                'districts.name as district_name', 'churches.name as church_name',
                'zones.id as zone_id', 'zones.name as zone_name', 'zones.type as zone_type',
            ])->toBase();
    }

    /** @return array<string, mixed> one report in the `latest` item shape */
    private static function item(object $r, string $timezone, bool $withForm): array
    {
        return [
            'id' => (int) $r->id,
            'reference_no' => $r->reference_no,
            // L213.1: the listing name beside the paper title.
            ...($withForm ? ['form' => ['key' => $r->form_key, 'title' => $r->form_name, 'display_name' => $r->form_display_name ?? $r->form_name]] : []),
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
}
