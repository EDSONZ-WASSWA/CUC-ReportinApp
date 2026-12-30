<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditedPeriod;
use App\Models\AuditFinding;
use App\Models\AuditorAssignment;
use App\Models\Church;
use App\Models\Period;
use App\Models\Submission;
use App\Services\ReportScope;
use App\Services\Treasury\AuditorAssignments;
use App\Services\Treasury\AuditWork;
use App\Services\Treasury\TreasuryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Phase 11 (L310, D51): auditor assignments, findings and audited periods. */
class AuditController extends Controller
{
    public function assignments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user' => ['nullable', 'integer'], 'church' => ['nullable', 'integer'], 'district' => ['nullable', 'integer'],
            'active' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in([AuditorAssignment::PENDING, AuditorAssignment::CONFIRMED, AuditorAssignment::DECLINED, AuditorAssignment::LAPSED, AuditorAssignment::CANCELLED])],
        ]);
        AuditorAssignments::lapse((int) $request->user()->conference_id);

        return response()->json(['data' => AuditorAssignments::list($data)->map(fn (AuditorAssignment $a) => AuditorAssignments::present($a))->values()]);
    }

    public function assign(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'church_id' => ['required_without:district_id', 'prohibits:district_id', 'nullable', 'integer'],
            'district_id' => ['required_without:church_id', 'nullable', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ]);
        $assignment = AuditorAssignments::assign($request->user(), $data);

        return response()->json(['assignment' => AuditorAssignments::present($assignment->fresh(['auditor:id,name', 'church', 'district', 'assigner:id,name', 'confirmer:id,name']))], 201);
    }

    public function confirmAssignment(Request $request, int $id): JsonResponse
    {
        return response()->json(['assignment' => AuditorAssignments::present(AuditorAssignments::confirm($id, $request->user()))]);
    }

    public function declineAssignment(Request $request, int $id): JsonResponse
    {
        return response()->json(['assignment' => AuditorAssignments::present(AuditorAssignments::decline($id, $request->user()))]);
    }

    public function endAssignment(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['ends_on' => ['required', 'date_format:Y-m-d']]);
        $assignment = AuditorAssignments::end($request->user(), $id, (string) $data['ends_on']);

        return response()->json(['assignment' => AuditorAssignments::present($assignment->fresh(['auditor:id,name', 'church', 'district', 'assigner:id,name', 'confirmer:id,name', 'ender:id,name']))]);
    }

    public function raise(Request $request, Submission $submission): JsonResponse
    {
        abort_unless(ReportScope::canView($request->user(), $submission), 403);
        $data = $request->validate([
            'note' => ['required', 'string', 'min:2', 'max:5000'],
            // L336.8: a repeating row by its 0-based place or by its id (`~k3x9m2p7qa`).
            'path' => ['nullable', 'string', 'max:200', 'regex:/^[a-z0-9_]+(\.([a-z0-9_]+|~[a-z0-9]{10})){0,4}$/'],
            'correction' => ['nullable', 'array'],
            'correction.path' => ['required_with:correction', 'string', 'max:200', 'regex:/^[a-z0-9_]+(\.([a-z0-9_]+|~[a-z0-9]{10})){1,4}$/'],
            'correction.value' => ['present_with:correction'],
            // L337.7: the value the auditor saw; when sent, a cell that holds another is 409 correction_stale.
            'correction.old' => ['sometimes', 'nullable'],
        ]);
        $finding = AuditWork::raise($request->user(), $submission, $data);

        return response()->json(['finding' => AuditWork::presentAll([$finding->load(['church', 'raiser:id,name', 'submission.formVersion'])], $request->user())[0]], 201);
    }

    public function submissionFindings(Request $request, Submission $submission): JsonResponse
    {
        abort_unless(ReportScope::canView($request->user(), $submission), 403);
        $list = AuditWork::visibleTo($request->user(), ['submission_id' => $submission->id]);

        return response()->json(['data' => AuditWork::presentAll($list, $request->user())]);
    }

    public function findings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([AuditFinding::OPEN, AuditFinding::ACCEPTED, AuditFinding::DISPUTED, AuditFinding::CLOSED])],
            'church' => ['nullable', 'integer'], 'district' => ['nullable', 'integer'],
        ]);
        $list = AuditWork::visibleTo($request->user(), $data);

        return response()->json(['data' => AuditWork::presentAll($list, $request->user())]);
    }

    public function answer(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['response' => ['required', Rule::in(['accept', 'dispute'])], 'note' => ['required', 'string', 'min:2', 'max:5000']]);
        $finding = AuditWork::answer($request->user(), AuditFinding::query()->findOrFail($id), (string) $data['response'], (string) $data['note']);

        return response()->json(['finding' => AuditWork::presentAll([$finding->fresh(['church', 'raiser:id,name', 'answerer:id,name', 'submission.formVersion'])], $request->user())[0]]);
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:5000']]);
        $finding = AuditWork::confirm($request->user(), AuditFinding::query()->findOrFail($id), $data['note'] ?? null);

        return response()->json(['finding' => AuditWork::presentAll([$finding->fresh(['church', 'raiser:id,name', 'answerer:id,name', 'confirmer:id,name', 'submission.formVersion'])], $request->user())[0]]);
    }

    public function markPeriod(Request $request): JsonResponse
    {
        $data = $request->validate([
            'church_id' => ['required', 'integer'], 'period_id' => ['required', 'integer'], 'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $mark = AuditWork::markPeriod($request->user(), Church::query()->findOrFail((int) $data['church_id']),
            Period::query()->findOrFail((int) $data['period_id']), $data['note'] ?? null);

        return response()->json(['audited_period' => $this->period($mark->load(['auditor:id,name', 'period']))], 201);
    }

    public function periods(Request $request): JsonResponse
    {
        $data = $request->validate(['church' => ['required', 'integer']]);
        $church = Church::query()->findOrFail((int) $data['church']);
        $user = $request->user();
        abort_unless(TreasuryAccess::isAuditorOf($user, (int) $church->id) || TreasuryAccess::readsGiving($user, $church) || $user->can('treasury.workspace'), 403);
        $marks = AuditedPeriod::query()->with(['auditor:id,name', 'period'])->where('church_id', $church->id)->orderByDesc('starts_on')->get();

        return response()->json(['data' => $marks->map(fn (AuditedPeriod $m) => $this->period($m))->values()]);
    }

    /** @return array<string, mixed> */
    private function period(AuditedPeriod $m): array
    {
        return [
            'id' => $m->id, 'church_id' => $m->church_id, 'period' => $m->period ? ['id' => $m->period->id, 'label' => $m->period->label] : null,
            'starts_on' => $m->starts_on?->toDateString(), 'ends_on' => $m->ends_on?->toDateString(),
            'by' => $m->auditor ? ['id' => $m->auditor->id, 'name' => $m->auditor->name] : null,
            'at' => $m->audited_at?->toIso8601String(), 'note' => $m->note,
        ];
    }
}
