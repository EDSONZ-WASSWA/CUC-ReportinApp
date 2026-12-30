<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\Submission;
use App\Services\AuditLogger;
use App\Services\SignOffService;
use App\Services\Treasury\SignOffRequirements;
use App\Support\ConferenceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 11 (L305.4, L307.4, B2): the Executive Treasurer's Official Use record and the churches' start dates. */
class TreasuryController extends Controller
{
    public function recordReceipt(Request $request, Submission $submission): JsonResponse
    {
        $this->receivable($submission);
        $data = $request->validate([
            'received_by' => ['required', 'string', 'min:2', 'max:120'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.ConferenceClock::today((int) $submission->conference_id)],
            'receipt_no' => ['required', 'string', 'min:1', 'max:40'],
        ]);
        $submission->forceFill(['conference_receipt' => [
            'received_by' => trim((string) $data['received_by']), 'date' => $data['date'], 'receipt_no' => trim((string) $data['receipt_no']),
            'recorded_by' => $request->user()->id, 'recorded_at' => now()->toIso8601String(),
        ]])->save();
        AuditLogger::record('treasury.receipt.record', $submission->conference_id, $request->user()->id, 'submission', $submission->id, [
            'reference_no' => $submission->reference_no,
        ]);

        return response()->json(['sign_off' => SignOffService::summary($submission->refresh())]);
    }

    public function clearReceipt(Request $request, Submission $submission): JsonResponse
    {
        $this->receivable($submission);
        $submission->forceFill(['conference_receipt' => null])->save();
        AuditLogger::record('treasury.receipt.clear', $submission->conference_id, $request->user()->id, 'submission', $submission->id, [
            'reference_no' => $submission->reference_no,
        ]);

        return response()->json(['sign_off' => SignOffService::summary($submission->refresh())]);
    }

    public function liveFrom(Request $request, Church $church): JsonResponse
    {
        $data = $request->validate(['treasury_live_from' => ['present', 'nullable', 'date_format:Y-m-d']]);
        self::setLiveFrom($church, $data['treasury_live_from'], (int) $request->user()->id);

        return response()->json(['church' => ['id' => $church->id, 'name' => $church->name, 'treasury_live_from' => $church->refresh()->treasury_live_from?->toDateString()]]);
    }

    /** Shared with the structure route (L307.4): audited `church.treasury_live_from`. */
    public static function setLiveFrom(Church $church, ?string $date, int $actorId): void
    {
        $before = $church->treasury_live_from?->toDateString();
        if ($before === $date) {
            return;
        }
        $church->forceFill(['treasury_live_from' => $date])->save();
        AuditLogger::record('church.treasury_live_from', $church->conference_id, $actorId, 'church', $church->id, ['from' => $before, 'to' => $date]);
    }

    private function receivable(Submission $submission): void
    {
        $submission->loadMissing(['form', 'formVersion']);
        if ($submission->status !== 'submitted' || ! SignOffRequirements::hasReceiptEntry((array) $submission->formVersion?->definition)) {
            throw AppException::invalid('no_receipt_entry', 'submission');
        }
    }
}
