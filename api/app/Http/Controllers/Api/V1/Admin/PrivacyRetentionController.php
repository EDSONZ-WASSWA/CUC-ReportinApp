<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Treasury\Retention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 11 (D47, L303.6): a system owner confirms the givers' retention period, so the monthly
 * `privacy:retention` job starts removing names. The IT admin sees the flag read-only. The owner
 * portal's `/retention` page confirms through the same service (L340.4).
 */
class PrivacyRetentionController extends Controller
{
    public function confirm(Request $request): JsonResponse
    {
        return response()->json(Retention::confirm($request->user(), $request->only(array_keys(Retention::CONFIRM_RULES))));
    }
}
