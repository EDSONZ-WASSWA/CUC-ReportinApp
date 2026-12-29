<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Intervention;
use App\Models\Submission;
use App\Models\User;
use App\Services\InterventionService;
use App\Services\SubmissionService;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Technical interventions (D62, D69, L245): the IT admin finds a report by its metadata, asks a
 * recipient with a reason, and opens it read-only while the grant is live. The recipients decide
 * from "Access requests". API_CONTRACT.md "Phase 9", Interventions.
 */
class InterventionController extends Controller
{
    /** Metadata only: reference, form, period, subject, status. */
    public function reportIndex(Request $request): JsonResponse
    {
        $input = $request->validate([
            'reference' => ['nullable', 'string', 'max:60'],
            'form' => ['nullable', 'string', 'max:60'],
            'period' => ['nullable', 'integer'],
            'district' => ['nullable', 'integer'],
        ]);
        $rows = Submission::query()->with(['form:id,key,name,display_name', 'period:id,label', 'district:id,name', 'zone:id,name', 'church:id,name'])
            ->whereIn('status', ['submitted', 'returned'])
            ->when($input['reference'] ?? null, fn (Builder $q, $ref) => $q->where('reference_no', 'like', '%'.Like::escape((string) $ref).'%'))
            ->when($input['form'] ?? null, fn (Builder $q, $key) => $q->whereHas('form', fn ($f) => $f->where('key', $key)))
            ->when($input['period'] ?? null, fn (Builder $q, $id) => $q->where('period_id', $id))
            ->when($input['district'] ?? null, fn (Builder $q, $id) => $q->where('district_id', $id))
            ->orderByDesc('submitted_at')->limit(100)->get(['id', 'reference_no', 'form_id', 'period_id', 'district_id', 'zone_id', 'church_id', 'status']);

        return response()->json(['data' => $rows->map(fn (Submission $s) => [
            'id' => $s->id,
            'reference_no' => $s->reference_no,
            'form' => ['key' => $s->form?->key, 'name' => $s->form?->name, 'display_name' => $s->form?->displayName()], // L214.3
            // L258.3: plain strings here.
            'period' => $s->period?->label,
            'subject' => SubmissionService::subjectName($s),
            'status' => $s->status,
        ])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'submission_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $submission = Submission::query()->findOrFail($input['submission_id']);
        $intervention = InterventionService::request($request->user(), $submission, $input['reason']);

        return response()->json(['intervention' => $this->one($intervention, $request->user())], 201);
    }

    /**
     * `scope=mine|to_decide` (default both), `status`, `pending=1` (= `status=pending`), paged in
     * SQL (L245.1): `{data, meta}`.
     */
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'scope' => ['nullable', 'string', Rule::in(['mine', 'to_decide'])],
            'status' => ['nullable', 'string', Rule::in(InterventionService::STATUSES)],
            'pending' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $request->user();
        $status = $input['status'] ?? ($request->boolean('pending') ? 'pending' : null);
        $page = InterventionService::listQuery($user, $input['scope'] ?? null, $status)->paginate((int) ($input['per_page'] ?? 25));
        $views = InterventionService::viewsOf($page->getCollection());

        return response()->json([
            'data' => $page->getCollection()->map(fn (Intervention $i) => InterventionService::present($i, $user, $views[$i->id] ?? []))->values(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ],
        ]);
    }

    public function show(Request $request, int $intervention): JsonResponse
    {
        return response()->json(['intervention' => $this->one(InterventionService::visible($request->user(), $intervention), $request->user())]);
    }

    /** Every look at the report under this intervention, newest first. */
    public function views(Request $request, int $intervention): JsonResponse
    {
        $found = InterventionService::visible($request->user(), $intervention);
        $views = InterventionService::viewsOf(collect([$found]))[$found->id] ?? [];
        $people = User::query()->whereIn('id', array_unique(array_map(fn (AuditLog $a) => (int) $a->user_id, $views)))->get(['id', 'name'])->keyBy('id');

        return response()->json(['data' => array_map(fn (AuditLog $a) => [
            'at' => $a->created_at?->toIso8601String(),
            'by' => ($p = $people->get((int) $a->user_id)) ? ['id' => $p->id, 'name' => $p->name] : null,
            // Views written before phase 9 were the JSON report.
            'format' => ($a->meta['format'] ?? 'report') === 'paper' ? 'paper' : 'report',
        ], $views)]);
    }

    public function approve(Request $request, Intervention $intervention): JsonResponse
    {
        $input = $request->validate(['hours' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('cuc.intervention_hours.max', 72)]]);
        $hours = (int) ($input['hours'] ?? config('cuc.intervention_hours.default', 24));

        return response()->json(['intervention' => $this->one(InterventionService::approve($intervention, $request->user(), $hours), $request->user())]);
    }

    public function refuse(Request $request, Intervention $intervention): JsonResponse
    {
        $input = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return response()->json(['intervention' => $this->one(InterventionService::refuse($intervention, $request->user(), $input['note'] ?? null), $request->user())]);
    }

    public function revoke(Request $request, Intervention $intervention): JsonResponse
    {
        return response()->json(['intervention' => $this->one(InterventionService::revoke($intervention, $request->user()), $request->user())]);
    }

    public function withdraw(Request $request, Intervention $intervention): JsonResponse
    {
        return response()->json(['intervention' => $this->one(InterventionService::withdraw($intervention, $request->user()), $request->user())]);
    }

    public function report(Request $request, Intervention $intervention): JsonResponse
    {
        return response()->json(['submission' => InterventionService::view($intervention, $request->user())]);
    }

    /** GET interventions/{id}/paper?locale= (L245.3): the paper view of a live grant, names hidden, never stored. */
    public function paper(Request $request, Intervention $intervention): JsonResponse
    {
        $locale = $request->validate([
            'locale' => ['nullable', 'string', Rule::in(ConfigController::languages((int) $request->user()->conference_id)['enabled'])],
        ])['locale'] ?? 'en';

        return response()->json(['paper' => InterventionService::paper($intervention, $request->user(), $locale)]);
    }

    /** @return array<string, mixed> */
    private function one(Intervention $intervention, User $user): array
    {
        return InterventionService::present($intervention->loadMissing(InterventionService::RELATIONS), $user);
    }
}
