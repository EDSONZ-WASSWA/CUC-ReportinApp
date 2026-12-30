<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Church;
use App\Models\Department;
use App\Models\District;
use App\Models\Posting;
use App\Models\User;
use App\Models\Zone;
use App\Services\Auth\SecondStep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * "Account changes by the IT admin" on Staff (L241.2, L256.4; `account_changes.view`, the three
 * officers): every create, password reset, second-step reset, email change and posting change an IT
 * admin made on a content account, newest first, read from the `account.changed_by_admin` entries.
 * L283.3: and a system owner's changes to an account that reads content, in the owner portal or at
 * the console (`account.changed_by_owner`), with `kind` and `via` on each row.
 */
class AccountChangesController extends Controller
{
    /** The audit actions read; a row's `kind` is its action with `_` for `.`. */
    private const KINDS = ['account.changed_by_admin', 'account.changed_by_owner'];

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $days = (int) ($input['days'] ?? 30);
        $page = AuditLog::query()
            ->where('conference_id', $request->user()->conference_id)
            ->whereIn('action', self::KINDS)
            ->where('created_at', '>=', now()->subDays($days))
            ->orderByDesc('id')
            ->paginate(25);

        $ids = $page->getCollection()->flatMap(fn (AuditLog $a) => [(int) $a->subject_id, (int) $a->user_id, (int) ($a->meta['confirmed_by'] ?? 0)])
            ->filter()->unique()->values();
        $people = User::query()->whereIn('id', $ids)->get(['id', 'name', 'conference_id'])->keyBy('id');
        $places = self::places($page->getCollection());
        // L265.4: the accounts' roles in one query for the page.
        $roles = SecondStep::roleNamesOf($people->values());

        return response()->json([
            'data' => $page->getCollection()->map(function (AuditLog $a) use ($people, $places, $roles) {
                $account = $people->get((int) $a->subject_id);
                $byOwner = $a->action === 'account.changed_by_owner';
                $via = $byOwner ? (($a->meta['via'] ?? null) === 'console' ? 'console' : 'portal') : 'app';
                $by = $a->user_id !== null ? $people->get((int) $a->user_id) : null;
                // L265.9: a seat or a delegation names the officer who confirmed it.
                $confirmedBy = isset($a->meta['confirmed_by']) ? $people->get((int) $a->meta['confirmed_by']) : null;
                $posting = $a->meta['posting'] ?? null;

                return [
                    'id' => $a->id,
                    'at' => $a->created_at?->toIso8601String(),
                    'kind' => str_replace('.', '_', $a->action),
                    'via' => $via,
                    'change' => $a->meta['change'] ?? null,
                    'account' => $account ? ['id' => $account->id, 'name' => $account->name, 'roles' => $roles[$account->id] ?? []] : null,
                    'by' => match (true) {
                        $by !== null => ['id' => $by->id, 'name' => $by->name],
                        $via === 'console' => ['id' => null, 'name' => (string) ($a->meta['operator'] ?? '')],
                        default => null,
                    },
                    'confirmed_by' => $confirmedBy ? ['id' => $confirmedBy->id, 'name' => $confirmedBy->name] : null,
                    'posting' => is_array($posting) ? [
                        'post_type' => $posting['post_type'] ?? null, 'position' => $posting['position'] ?? null,
                        'target' => self::target($posting, $places),
                    ] : null,
                ];
            })->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** The audit entry keeps the post type and the place's id; the feed names it (L259.3). */
    private const TARGET_TYPES = [
        Posting::TYPE_ZONE => ['zone', Zone::class],
        Posting::TYPE_DISTRICT => ['district', District::class],
        Posting::TYPE_CHURCH => ['church', Church::class],
        Posting::TYPE_UNIT => ['department', Department::class],
    ];

    /**
     * The names of every place on the page, one query per kind; retired and removed places keep
     * their names.
     *
     * @param  Collection<int, AuditLog>  $entries
     * @return array<string, array<int, string>>
     */
    private static function places($entries): array
    {
        $ids = [];
        foreach ($entries as $a) {
            $posting = $a->meta['posting'] ?? null;
            $kind = is_array($posting) ? (self::TARGET_TYPES[$posting['post_type'] ?? ''] ?? null) : null;
            if ($kind !== null && is_numeric($posting['target'] ?? null)) {
                $ids[$kind[0]][] = (int) $posting['target'];
            }
        }
        $names = [];
        foreach (self::TARGET_TYPES as [$type, $model]) {
            $names[$type] = empty($ids[$type]) ? [] : $model::withTrashed()->whereIn('id', array_unique($ids[$type]))->pluck('name', 'id')->all();
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $posting
     * @param  array<string, array<int, string>>  $places
     * @return array{type: string, id: int, name: ?string}|null
     */
    private static function target(array $posting, array $places): ?array
    {
        $kind = self::TARGET_TYPES[$posting['post_type'] ?? ''] ?? null;
        if ($kind === null || ! is_numeric($posting['target'] ?? null)) {
            return null;
        }
        $id = (int) $posting['target'];

        return ['type' => $kind[0], 'id' => $id, 'name' => $places[$kind[0]][$id] ?? null];
    }
}
