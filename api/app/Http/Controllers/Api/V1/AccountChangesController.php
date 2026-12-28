<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\SecondStep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Account changes by the IT admin" on Staff (L241.2, L256.4; `account_changes.view`, the three
 * officers): every create, password reset, second-step reset, email change and posting change an IT
 * admin made on a content account, newest first, read from the `account.changed_by_admin` entries.
 */
class AccountChangesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $days = (int) ($input['days'] ?? 30);
        $page = AuditLog::query()
            ->where('conference_id', $request->user()->conference_id)
            ->where('action', 'account.changed_by_admin')
            ->where('created_at', '>=', now()->subDays($days))
            ->orderByDesc('id')
            ->paginate(25);

        $ids = $page->getCollection()->flatMap(fn (AuditLog $a) => [(int) $a->subject_id, (int) $a->user_id])->filter()->unique()->values();
        $people = User::query()->whereIn('id', $ids)->get(['id', 'name', 'conference_id'])->keyBy('id');

        return response()->json([
            'data' => $page->getCollection()->map(function (AuditLog $a) use ($people) {
                $account = $people->get((int) $a->subject_id);
                $by = $people->get((int) $a->user_id);
                $posting = $a->meta['posting'] ?? null;

                return [
                    'id' => $a->id,
                    'at' => $a->created_at?->toIso8601String(),
                    'change' => $a->meta['change'] ?? null,
                    'account' => $account ? ['id' => $account->id, 'name' => $account->name, 'roles' => SecondStep::roleNames($account)] : null,
                    'by' => $by ? ['id' => $by->id, 'name' => $by->name] : null,
                    'posting' => is_array($posting) ? [
                        'post_type' => $posting['post_type'] ?? null, 'position' => $posting['position'] ?? null, 'target' => $posting['target'] ?? null,
                    ] : null,
                ];
            })->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
