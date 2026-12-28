<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\EditRequest;
use App\Services\SubmissionEditService;
use App\Services\SubmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** D35: the IT admin decides "ask to edit" requests (edit_requests.decide). Metadata only, no answers. */
class EditRequestAdminController extends Controller
{
    /**
     * L247.2: pending, granted (a live grant), refused or expired (a grant whose end has passed,
     * early or not), paged in SQL.
     */
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'status' => ['nullable', 'string', 'in:pending,granted,refused,expired'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $page = EditRequest::query()->with(['submission.form', 'submission.period', 'submission.district', 'submission.zone', 'submission.church', 'requester', 'decider'])
            ->when($input['status'] ?? null, fn ($q, $status) => match ($status) {
                'granted' => $q->where('status', 'granted')->where('grant_ends_at', '>', now()),
                'expired' => $q->where('status', 'granted')->where(fn ($w) => $w->whereNull('grant_ends_at')->orWhere('grant_ends_at', '<=', now())),
                default => $q->where('status', $status),
            })
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($input['per_page'] ?? 25));

        return response()->json([
            'data' => $page->getCollection()->map(fn (EditRequest $r) => self::present($r))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function grant(Request $request, EditRequest $editRequest): JsonResponse
    {
        $input = $request->validate(['hours' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('cuc.edit_grant_hours.max', 168)]]);
        $hours = (int) ($input['hours'] ?? config('cuc.edit_grant_hours.default', 24));

        return response()->json(['edit_request' => self::present(SubmissionEditService::grant($editRequest, $request->user(), $hours))]);
    }

    public function refuse(Request $request, EditRequest $editRequest): JsonResponse
    {
        $input = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return response()->json(['edit_request' => self::present(SubmissionEditService::refuse($editRequest, $request->user(), $input['note'] ?? null))]);
    }

    /** Ends a live grant now (L247.2); the requester is told. */
    public function end(Request $request, EditRequest $editRequest): JsonResponse
    {
        return response()->json(['edit_request' => self::present(SubmissionEditService::endGrant($editRequest, $request->user()))]);
    }

    /** @return array<string, mixed> */
    private static function present(EditRequest $r): array
    {
        $s = $r->submission;

        return [
            'id' => $r->id,
            // The filter's word: a grant whose end has passed reads `expired`.
            'status' => $r->status === 'granted' && ! $r->isLiveGrant() ? 'expired' : $r->status,
            'form' => $s?->form?->name,
            'form_display_name' => $s?->form?->displayName(), // L214.3
            'period' => $s?->period?->label,
            'subject' => $s ? SubmissionService::subjectName($s) : null,
            'reference_no' => $s?->reference_no,
            'requester' => $r->requester ? ['id' => $r->requester->id, 'name' => $r->requester->name] : null,
            'reason' => $r->reason,
            'requested_at' => $r->created_at?->toIso8601String(),
            'decided_at' => $r->decided_at?->toIso8601String(),
            'grant_ends_at' => $r->grant_ends_at?->toIso8601String(),
            'decided_by' => $r->decider ? ['id' => $r->decider->id, 'name' => $r->decider->name] : null,
            'decision_note' => $r->decision_note,
            'grant_hours' => $r->grant_hours,
            'ended_early' => $r->ended_at !== null,
        ];
    }
}
