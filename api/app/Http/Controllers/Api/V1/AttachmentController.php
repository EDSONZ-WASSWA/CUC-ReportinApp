<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Submission;
use App\Services\GivingAccess;
use App\Services\ReportScope;
use App\Services\SectionVisibility;
use App\Services\Treasury\SignOffRequirements;
use App\Services\Treasury\TreasuryRollups;
use App\Support\ConferenceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Photo/file attachments on draft reports (spec: "optional photo of a stamped page"). */
class AttachmentController extends Controller
{
    /** Max upload size in KB (spec: photos compressed on-device to ~1MB, hard cap 5MB). */
    private const MAX_KB = 5120;

    public function store(Request $request, Submission $submission): JsonResponse
    {
        abort_unless(ReportScope::canFillSubmission($request->user(), $submission), 403);
        $slip = in_array((string) $request->input('field_key'), $this->slipFields($submission), true);
        // Phase 11 (L305.2): a slip field takes files after the report is sent, until it is final.
        if ($slip && $submission->status === 'submitted') {
            $this->open($submission);
        } else {
            abort_unless(in_array($submission->status, ['draft', 'returned'], true), 422, 'Attachments can only be added to an open draft.');
        }

        $data = $request->validate([
            'file' => ['required', 'file', 'mimetypes:image/jpeg,image/png,application/pdf', 'max:'.self::MAX_KB],
            'field_key' => ['required', 'string', 'max:128'],
            ...($slip ? $this->slipRules($submission, true) : []),
        ]);

        $file = $data['file'];
        $path = 'attachments/'.$submission->id.'/'.Str::uuid().'.'.$file->getClientOriginalExtension();
        Storage::put($path, $file->getContent());

        $attachment = Attachment::create([
            'submission_id' => $submission->id,
            'field_key' => $data['field_key'],
            'path' => $path,
            'mime' => $file->getMimeType() ?: $file->getClientMimeType(),
            'size' => $file->getSize(),
            'checksum' => hash_file('sha256', $file->getRealPath()),
            'uploaded_by' => $request->user()->id,
            ...($slip ? [
                'banking_date' => $data['banking_date'], 'amount' => $data['amount'],
                'currency_code' => TreasuryRollups::currency((int) $submission->conference_id),
            ] : []),
        ]);

        return response()->json(['attachment' => $this->present($attachment)], 201);
    }

    /** Phase 11 (L305.2): a slip's banking date and amount, by its uploader or a treasurer of the church, until final. */
    public function update(Request $request, Attachment $attachment): JsonResponse
    {
        $submission = $attachment->submission;
        abort_unless($submission && ReportScope::canFillSubmission($request->user(), $submission), 403);
        abort_unless(in_array((string) $attachment->field_key, $this->slipFields($submission), true), 422, 'Only a deposit slip has a banking date and an amount.');
        $this->open($submission);
        $data = $request->validate($this->slipRules($submission, false));
        $attachment->forceFill(array_intersect_key($data, ['banking_date' => 1, 'amount' => 1]))->save();

        return response()->json(['attachment' => $this->present($attachment->refresh())]);
    }

    public function show(Request $request, Attachment $attachment): StreamedResponse
    {
        $submission = $attachment->submission;
        $user = $request->user();
        abort_unless($submission && ReportScope::canView($user, $submission), 403);
        // Routing and giving apply to files as to answers (D2, D68).
        abort_unless(SectionVisibility::canSeeAttachment($user, $submission, (string) $attachment->field_key), 403);
        abort_unless(Storage::exists($attachment->path), 404);
        if (SectionVisibility::attachmentShowsGiving($submission, (string) $attachment->field_key)) {
            GivingAccess::record($user, $submission, 'attachment');
        }

        return Storage::download($attachment->path, basename($attachment->path), [
            'Content-Type' => $attachment->mime,
        ]);
    }

    public function destroy(Request $request, Attachment $attachment): JsonResponse
    {
        $submission = $attachment->submission;
        abort_unless($submission && ReportScope::canFillSubmission($request->user(), $submission), 403);
        if ($submission->status === 'submitted' && in_array((string) $attachment->field_key, $this->slipFields($submission), true)) {
            // L315.5.8: under the report's row lock, as the pastor's sign-off checks the slip.
            DB::transaction(function () use ($submission, $attachment) {
                $locked = Submission::withoutGlobalScope('conference')->lockForUpdate()->findOrFail($submission->id);
                $this->open($locked);
                $attachment->delete();
            });
        } else {
            abort_unless(in_array($submission->status, ['draft', 'returned'], true), 422, 'Attachments can only be removed from an open draft.');
            $attachment->delete();
        }

        Storage::delete($attachment->path);

        return response()->json(['deleted' => true]);
    }

    private function present(Attachment $a): array
    {
        return [
            'id' => $a->id,
            'field_key' => $a->field_key,
            'mime' => $a->mime,
            'size' => $a->size,
            'checksum' => $a->checksum,
            'uploaded_by' => $a->uploaded_by,
            'created_at' => $a->created_at?->toIso8601String(),
            // Phase 11 (L305.2): a deposit slip's banking date and amount (null on other files).
            'banking_date' => $a->banking_date?->toDateString(),
            'amount' => $a->amount === null ? null : (string) $a->amount,
            'currency' => $a->currency_code,
        ];
    }

    /** @return list<string> */
    private function slipFields(Submission $submission): array
    {
        return SignOffRequirements::slipFields((array) ($submission->formVersion?->definition ?? []));
    }

    /** A sent report's slips change until it is final (`409 finalised`) or its period is audited. */
    private function open(Submission $submission): void
    {
        if ($submission->finalised_at !== null) {
            throw AppException::conflict('finalised');
        }
        $audited = SignOffRequirements::auditedPeriod($submission);
        if ($audited !== null) {
            throw new AppException(409, 'period_audited', ['name' => (string) $audited->auditor?->name, 'date' => (string) $audited->audited_at?->format('j M Y')],
                details: ['by' => $audited->auditor?->name, 'at' => $audited->audited_at?->toIso8601String()]);
        }
    }

    private function slipRules(Submission $submission, bool $required): array
    {
        $week = $submission->period?->starts_on?->toDateString() ?? '1900-01-01';
        $today = ConferenceClock::today((int) $submission->conference_id);
        $need = $required ? 'required' : 'sometimes';

        return [
            'banking_date' => [$need, 'date_format:Y-m-d', 'after_or_equal:'.$week, 'before_or_equal:'.$today],
            'amount' => [$need, 'regex:/^\d{1,16}(\.\d{1,4})?$/', 'not_regex:/^0+(\.0+)?$/'],
        ];
    }
}
