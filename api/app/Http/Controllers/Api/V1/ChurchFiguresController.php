<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\District;
use App\Models\Form;
use App\Models\Metric;
use App\Models\Period;
use App\Models\Submission;
use App\Services\Reports\ChurchFigures;
use App\Services\ReportScope;
use App\Services\Structure\StructureTimeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Per-church headline figures of one district for one period — the table inside an
 * expanded district of the grouped Reports view. Read from metrics (never answers JSON),
 * the same flattened figures the dashboards quote.
 */
class ChurchFiguresController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'district_id' => ['required', 'integer'],
            'period_id' => ['required', 'integer'],
        ]);
        $district = District::query()->findOrFail((int) $request->query('district_id'));
        $period = Period::query()->findOrFail((int) $request->query('period_id'));
        $figures = new ChurchFigures($request->user(), $period);

        // G10: each figure needs the caller to see the form it comes from; a column they may not see
        // is null and named in `hidden`. Seeing none of them is a refusal.
        $columns = array_keys(ChurchFigures::FIGURES);
        if ($figures->sources() === []) {
            // L211.9: no figure source configured: no figures, not a refusal, for whoever sees the district.
            abort_unless(ReportScope::seesDistricts($request->user(), [(int) $district->id]), 403, __('cuc.errors.district_outside_scope'));

            return response()->json(['data' => [], 'totals' => array_fill_keys($columns, null), 'hidden' => []]);
        }
        $hidden = array_values(array_filter($columns, fn (string $c) => ! $figures->sees($c, $district->id)));
        abort_if(count($hidden) === count($columns), 403, __('cuc.errors.district_outside_scope'));
        $sources = collect($figures->sources())->except($hidden);
        $forms = $figures->forms()->map(fn (Form $f) => $f->id);

        // The churches listed in the district on the period's start (L17).
        $churches = Church::query()
            ->whereIn('id', StructureTimeline::churchIds($district->id, $period->starts_on->toDateString()))
            ->orderBy('sort')->orderBy('name')
            ->get(['id', 'name', 'type']);

        $fieldToColumn = [];
        foreach ($sources as $column => [$formKey, $fieldKey]) {
            $fieldToColumn[($forms[$formKey] ?? 0).'|'.$fieldKey][] = $column;
        }

        // Only submitted reports count — the same rule as the dashboard's submission status.
        $values = $sources->isEmpty() ? collect() : Metric::query()
            ->whereIn('form_id', $sources->map(fn ($source) => $forms[$source[0]] ?? 0)->unique()->values())
            ->where('period_id', $period->id)
            ->where('district_id', $district->id)
            ->whereNotNull('church_id')
            ->where('row_key', '!=', '_totals')
            ->whereIn('field_key', $sources->pluck(1)->unique()->values())
            ->whereIn('submission_id', Submission::query()->where('status', 'submitted')->select('id'))
            ->get(['form_id', 'field_key', 'church_id', 'value_num']);

        $byChurch = [];
        foreach ($values as $metric) {
            foreach ($fieldToColumn[$metric->form_id.'|'.$metric->field_key] ?? [] as $column) {
                $byChurch[$metric->church_id][$column] = ($byChurch[$metric->church_id][$column] ?? 0) + (float) $metric->value_num;
            }
        }

        $shown = array_values(array_diff($columns, $hidden));
        $totals = array_fill_keys($shown, 0);
        $rows = $churches->map(function (Church $church) use ($byChurch, &$totals, $shown, $hidden) {
            $row = ['church_id' => $church->id, 'name' => $church->name, 'type' => $church->type];
            foreach ($shown as $column) {
                $value = self::number($byChurch[$church->id][$column] ?? 0);
                $row[$column] = $value;
                $totals[$column] += $value;
            }

            return $row + array_fill_keys($hidden, null);
        })->values();

        return response()->json([
            'data' => $rows,
            'totals' => array_map(self::number(...), $totals) + array_fill_keys($hidden, null),
            'hidden' => $hidden,
        ]);
    }

    /** Whole numbers as ints so the JSON reads 412, not 412.0; money keeps its cents if any. */
    private static function number(float|int $value): float|int
    {
        return floor($value) == $value ? (int) $value : round($value, 4);
    }
}
