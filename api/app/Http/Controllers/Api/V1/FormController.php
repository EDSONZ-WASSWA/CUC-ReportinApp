<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\Period;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FormController extends Controller
{
    /** Published forms with the periods a reporter can file for (open or due windows). */
    public function index(Request $request): JsonResponse
    {
        $forms = Form::query()
            ->where('status', 'published')
            ->whereNotNull('current_version_id')
            ->orderBy('key')
            ->get();

        return response()->json(['data' => $forms->map(fn (Form $f) => [
            'key' => $f->key,
            'name' => $f->name,
            'cycle' => $f->cycle,
            'subject_level' => $f->subject_level,
            'department' => $f->department?->name,
        ])->values()]);
    }

    /** The current published definition plus recent periods of its cycle. */
    public function show(Form $form): JsonResponse
    {
        $version = $form->currentVersion;
        abort_if(! $version, 404);

        $periods = Period::query()
            ->where('cycle', $form->cycle)
            ->orderByDesc('year')->orderByDesc('number')
            ->limit(8)
            ->get();

        return response()->json([
            'form' => [
                'key' => $form->key,
                'name' => $form->name,
                'cycle' => $form->cycle,
                'subject_level' => $form->subject_level,
                'version' => $version->version,
            ],
            'definition' => $version->definition,
            'periods' => $periods->map(fn (Period $p) => [
                'id' => $p->id,
                'label' => $p->label,
                'year' => $p->year,
                'number' => $p->number,
                'starts_on' => $p->starts_on->toDateString(),
                'ends_on' => $p->ends_on->toDateString(),
                'due_on' => $form->dueOn($p)->toDateString(),
                'open' => $p->ends_on->isPast() || $p->starts_on->isPast(),
            ])->values(),
        ]);
    }
}
