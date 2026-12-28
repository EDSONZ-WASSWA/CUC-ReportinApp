<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\Period;
use App\Models\ReportingPolicy;
use App\Services\PolicyApproval;
use App\Services\ReportingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** D33, D34: reporting policy rows (send gate, due rule, reminders, edit window), effective from the next period. */
class ReportingPolicyController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = ReportingPolicy::query()->with('form:id,key')->orderBy('scope')->orderBy('cycle')->orderBy('key')->orderBy('effective_from')->get();

        return response()->json(['data' => $rows->map(fn (ReportingPolicy $p) => [
            'id' => $p->id, 'scope' => $p->scope, 'cycle' => $p->cycle, 'form' => $p->form?->key,
            'key' => $p->key, 'value' => $p->value, 'effective_from' => $p->effective_from?->toDateString(), 'note' => $p->note,
            'approval' => PolicyApproval::of($p),
        ])->values(), 'defaults' => ReportingRules::DEFAULTS]);
    }

    public function update(Request $request): JsonResponse
    {
        // L256.15, L261: every policy written names its approval (send_gate_monthly_forms included).
        [$input, $form] = $this->input($request, PolicyApproval::rules($request->user()->conference_id));
        $approval = PolicyApproval::from($input);
        $row = ReportingRules::put($request->user(), $input['scope'], $input['cycle'] ?? null, $form, $input['key'], $input['value'], $input['note'] ?? null, approval: $approval);

        return response()->json(['policy' => [
            'id' => $row->id, 'scope' => $row->scope, 'cycle' => $row->cycle, 'form' => $form?->key,
            'key' => $row->key, 'value' => $row->value, 'effective_from' => $row->effective_from?->toDateString(),
            'note' => $row->note, 'approval' => $approval,
        ]]);
    }

    /** What a change would touch: the first period it applies to, and the forms of that cycle. */
    public function preview(Request $request): JsonResponse
    {
        [$input, $form] = $this->input($request);
        ReportingRules::assertValid($input['key'], $input['value']);
        $cycle = $form?->cycle ?? $input['cycle'];
        $from = ReportingRules::nextEffectiveFrom($cycle);
        $periods = Period::query()->where('cycle', $cycle)->where('starts_on', '>=', $from)->orderBy('starts_on')->limit(4)->get(['id', 'label']);
        $forms = $form ? [$form->key] : Form::query()->readable()->where('cycle', $cycle)->orderBy('key')->pluck('key')->all();

        return response()->json([
            'effective_from' => $from,
            'periods' => $periods->map(fn (Period $p) => ['id' => $p->id, 'label' => $p->label])->values(),
            'forms' => $forms,
        ]);
    }

    /**
     * @param  array<string, list<string>>  $extra  more rules (the approval, on a write)
     * @return array{0: array<string, mixed>, 1: ?Form}
     */
    private function input(Request $request, array $extra = []): array
    {
        $input = $request->validate($extra + [
            'scope' => ['required', Rule::in(['cycle', 'form'])],
            'cycle' => ['required_if:scope,cycle', 'nullable', Rule::in(ReportingRules::CYCLES)],
            'form_key' => ['required_if:scope,form', 'nullable', 'string'],
            'key' => ['required', Rule::in(ReportingRules::KEYS)],
            'value' => ['present'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $form = $input['scope'] === 'form' ? Form::query()->where('key', $input['form_key'])->firstOrFail() : null;

        return [$input, $form];
    }
}
