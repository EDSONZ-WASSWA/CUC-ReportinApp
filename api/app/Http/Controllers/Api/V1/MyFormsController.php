<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\MyFormsList;
use App\Services\ReportingRules;
use App\Support\ConferenceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET my/forms: what the caller fills, sorted by what needs attention first. The current period of
 * each form and every earlier period that ended in the last 12 months with no sent report (L173,
 * L194; see MyFormsList); `include_past=1` gives the current period and the 4 before it, whatever
 * their status.
 */
class MyFormsController extends Controller
{
    private const STATUS_ORDER = [
        'returned' => 0, 'overdue' => 1, 'due_soon' => 2, 'draft' => 3,
        'not_started' => 4, 'late' => 5, 'submitted' => 6,
    ];

    public function forms(Request $request): JsonResponse
    {
        $user = $request->user();
        $includePast = $request->boolean('include_past');

        // Read-only: postings and delegations are read once for the whole list.
        $items = $user->withPostingMemo(fn () => MyFormsList::items($user, $includePast));

        usort($items, fn ($a, $b) => (self::STATUS_ORDER[$a['display_status']] ?? 9) <=> (self::STATUS_ORDER[$b['display_status']] ?? 9)
            ?: strcmp($b['period']['due_on'], $a['period']['due_on']));
        $items = array_map(fn (array $item) => array_filter($item, fn ($key) => ! str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY), $items);

        return response()->json([
            'data' => array_values($items),
            // The reminder window in force today (monthly cycle policy, D34), in the old list shape.
            'meta' => array_intersect_key(
                ReportingRules::legacySettings((int) $user->conference_id, ConferenceClock::today()),
                array_flip(['reminder_days_before', 'reminder_days_after']),
            ),
        ]);
    }
}
