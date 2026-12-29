<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\Submission;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * High-risk operations: permanent purge of soft-deleted rows (confirmation phrase + audit first, in
 * a transaction). The audit log moved to AuditLogController (L243). The platform-owner support
 * window was removed in phase 1 (D62: report content only through recipient-approved interventions).
 */
class OpsAdminController extends Controller
{
    private const PURGEABLE = [
        'users' => User::class,
        'submissions' => Submission::class,
        'churches' => Church::class,
    ];

    /**
     * Permanent deletion of a soft-deleted record. Requires typing the confirmation phrase
     * "PERMANENTLY DELETE" so it cannot be triggered by accident; the audit row is written
     * before the delete inside the same transaction.
     */
    public function purge(Request $request): JsonResponse
    {
        $input = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', array_keys(self::PURGEABLE))],
            'id' => ['required', 'integer'],
            'confirm' => ['required', 'string'],
        ]);
        if ($input['confirm'] !== 'PERMANENTLY DELETE') {
            throw AppException::invalid('purge_confirm', 'confirm');
        }
        $model = self::PURGEABLE[$input['type']];
        $row = $model::query()->withTrashed()->where('conference_id', $request->user()->conference_id)
            ->whereKey($input['id'])->whereNotNull('deleted_at')->first()
            ?? throw AppException::notFound('not_soft_deleted');

        DB::transaction(function () use ($row, $input, $request) {
            AuditLogger::record('data.purge', $request->user()->conference_id, $request->user()->id, $input['type'], $input['id'], [
                'label' => $row->name ?? $row->reference_no ?? null,
            ]);
            $row->forceDelete();
        });

        return response()->json(['ok' => true]);
    }
}
