<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Services\SubmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubmissionController extends Controller
{
    /** Get or create the caller's draft for a form and period. */
    public function draft(Request $request, Form $form, Period $period): JsonResponse
    {
        abort_if($period->cycle !== $form->cycle, 422, 'That period does not belong to this form’s cycle.');
        $submission = SubmissionService::draft($request->user(), $form, $period);

        return response()->json(['submission' => $this->present($submission, true)]);
    }

    /** Save draft answers (autosave). Body: { answers: {...}, na_flags: {...} } */
    public function save(Request $request, Submission $submission): JsonResponse
    {
        $this->ownSubmission($request, $submission);
        $input = $request->validate([
            'answers' => ['required', 'array'],
            'na_flags' => ['nullable', 'array'],
        ]);
        $submission = SubmissionService::saveDraft($submission, $input['answers'], $input['na_flags'] ?? []);

        return response()->json(['submission' => $this->present($submission, true)]);
    }

    /** Submit. Body: { acknowledged_warnings: [...], warning_notes: {...} } */
    public function submit(Request $request, Submission $submission): JsonResponse
    {
        $this->ownSubmission($request, $submission);
        $input = $request->validate([
            'acknowledged_warnings' => ['nullable', 'array'],
            'acknowledged_warnings.*' => ['string'],
            'warning_notes' => ['nullable', 'array'],
        ]);
        $submission = SubmissionService::submit(
            $submission,
            $request->user(),
            $input['acknowledged_warnings'] ?? [],
            $input['warning_notes'] ?? [],
        );

        return response()->json(['submission' => $this->present($submission, true)]);
    }

    /** The caller's own submissions, newest first — the My Forms / My Data list. */
    public function mine(Request $request): JsonResponse
    {
        $subject = $request->user()->postings()->where('status', 'active')->first();
        $query = Submission::query()
            ->with(['form', 'period'])
            ->orderByDesc('updated_at')
            ->limit(100);
        if ($subject) {
            $query->where('district_id', $subject->district_id);
        } else {
            $query->where('submitted_by', $request->user()->id);
        }

        return response()->json(['data' => $query->get()->map(fn (Submission $s) => $this->present($s))->values()]);
    }

    public function show(Request $request, Submission $submission): JsonResponse
    {
        $this->ownSubmission($request, $submission);

        return response()->json(['submission' => $this->present($submission, true)]);
    }

    private function ownSubmission(Request $request, Submission $submission): void
    {
        $user = $request->user();
        $owns = $submission->district_id
            && $user->postings()->where('status', 'active')->where('district_id', $submission->district_id)->exists();
        $isSubmitter = $submission->submitted_by === $user->id;
        abort_unless($owns || $isSubmitter, 403, 'This report belongs to another district.');
    }

    /** @return array<string, mixed> */
    private function present(Submission $s, bool $withAnswers = false): array
    {
        $out = [
            'id' => $s->id,
            'form_key' => $s->form->key,
            'form_name' => $s->form->name,
            'period' => $s->period ? [
                'id' => $s->period->id,
                'label' => $s->period->label,
                'due_on' => $s->period->due_on->toDateString(),
            ] : null,
            'status' => $s->status,
            'completeness_pct' => (float) $s->completeness_pct,
            'is_late' => $s->is_late,
            'reference_no' => $s->reference_no,
            'submitted_at' => $s->submitted_at?->toIso8601String(),
            'answers_version' => $s->answers_version,
        ];
        if ($withAnswers) {
            $out['answers'] = $s->answers;
            $out['definition'] = $s->formVersion->definition;
        }

        return $out;
    }
}
