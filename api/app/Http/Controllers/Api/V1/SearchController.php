<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Submission;
use App\Services\ReportScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET search?q= — top-bar lookup over reports the caller may already see.
 * ReportScope decides visibility; the query only narrows it further (spec 7.8).
 */
class SearchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:64'],
        ]);
        // Escape LIKE wildcards so a literal "%" or "_" cannot widen the match.
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $input['q']).'%';

        $data = ReportScope::submissionsQuery($request->user())
            // period.due_on/ends_on must ride along: displayStatus() calls Form::dueOn().
            ->with(['form:id,name,display_name,due_rule', 'period:id,label,starts_on,ends_on,due_on', 'district:id,name', 'zone:id,name'])
            ->where(function (Builder $query) use ($like) {
                $query->where('reference_no', 'like', $like)
                    ->orWhereHas('district', fn (Builder $d) => $d->where('name', 'like', $like))
                    // L213.1: the listing name finds the form too.
                    ->orWhereHas('form', fn (Builder $f) => $f->where(fn (Builder $n) => $n->where('name', 'like', $like)->orWhere('display_name', 'like', $like)));
            })
            ->orderByDesc('period_id')
            ->orderBy('district_id')
            ->limit(10)
            ->get()
            ->map(fn (Submission $s) => [
                'id' => $s->id,
                'reference_no' => $s->reference_no,
                'form' => $s->form?->name,
                'form_display_name' => $s->form?->displayName(),
                'period' => $s->period?->label,
                'subject' => $s->district?->name ?? $s->zone?->name,
                'status' => ReportScope::displayStatus($s),
            ])
            ->values();

        return response()->json(['data' => $data]);
    }
}
