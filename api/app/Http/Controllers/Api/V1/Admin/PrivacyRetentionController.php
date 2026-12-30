<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Conference;
use App\Services\AuditLogger;
use App\Support\Settings\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 11 (D47, L303.6): a system owner confirms the givers' retention period, so the monthly
 * `privacy:retention` job starts removing names. The IT admin sees the flag read-only.
 */
class PrivacyRetentionController extends Controller
{
    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conference_id' => ['required', 'integer'],
            'confirmed' => ['required', 'boolean'],
            'note' => ['required', 'string', 'min:2', 'max:500'],
        ]);
        $conference = Conference::query()->findOrFail((int) $data['conference_id']);
        $confirmed = (bool) $data['confirmed'];
        $settings = Settings::instance();
        $settings->write((int) $conference->id, 'privacy.retention_confirmed', $confirmed);
        $settings->forget((int) $conference->id);
        AuditLogger::record('privacy.retention.confirm', (int) $conference->id, $request->user()->id, 'conference', $conference->id, [
            'confirmed' => $confirmed, 'note' => mb_substr(trim((string) $data['note']), 0, 500),
        ]);

        return response()->json(['conference_id' => $conference->id, 'confirmed' => $confirmed]);
    }
}
