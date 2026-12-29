<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\SupportIssue;
use App\Models\User;
use App\Notifications\SupportEscalationNotification;
use App\Services\AuditLogger;
use App\Services\BackupService;
use App\Services\OwnerAlerts;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The support log (L253, `support.manage`): the IT admin's record of problems people report, with
 * the reporter, the account concerned, a category, a state and the resolution. No report content:
 * the form warns, an issue names a report by its reference only, and the audit entries hold field
 * names and states, never the title, description, resolution, reporter's name or reference.
 */
class SupportIssueAdminController extends Controller
{
    /** The fields whose change is audited by name (`support.update {changed}`). */
    private const FIELDS = ['title', 'category', 'status', 'description', 'resolution', 'reporter_user_id', 'reporter_name', 'account_id', 'reference_no'];

    private const RELATIONS = ['reporter:id,name', 'account:id,name', 'creator:id,name', 'resolver:id,name'];

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'status' => ['nullable', 'string', 'max:100', function (string $attribute, mixed $value, \Closure $fail) {
                foreach (explode(',', (string) $value) as $status) {
                    if (! in_array(trim($status), SupportIssue::STATUSES, true)) {
                        $fail(__('validation.in', ['attribute' => $attribute]));

                        return;
                    }
                }
            }],
            'category' => ['nullable', 'string', Rule::in(SupportIssue::CATEGORIES)],
            'account_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $statuses = filled($input['status'] ?? null) ? array_map('trim', explode(',', (string) $input['status'])) : [];
        $page = SupportIssue::query()
            ->when($statuses !== [], fn (Builder $q) => $q->whereIn('status', $statuses))
            ->when(filled($input['category'] ?? null), fn (Builder $q) => $q->where('category', $input['category']))
            ->when(isset($input['account_id']), fn (Builder $q) => $q->where('account_id', (int) $input['account_id']))
            ->when(filled($input['search'] ?? null), function (Builder $q) use ($input) {
                $term = '%'.Like::escape(trim((string) $input['search'])).'%';
                $q->where(fn (Builder $w) => $w->where('title', 'like', $term)->orWhere('description', 'like', $term)
                    ->orWhere('reporter_name', 'like', $term)->orWhere('reference_no', 'like', $term));
            })
            ->with(self::RELATIONS)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($input['per_page'] ?? 25));

        return response()->json([
            'data' => $page->getCollection()->map(fn (SupportIssue $i) => self::row($i))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $input = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'category' => ['required', 'string', Rule::in(SupportIssue::CATEGORIES)],
            ...$this->optionalRules($user->conference_id),
        ]);
        $issue = DB::transaction(function () use ($input, $user) {
            $issue = SupportIssue::query()->create([
                'conference_id' => $user->conference_id,
                'title' => $input['title'],
                'category' => $input['category'],
                'status' => SupportIssue::OPEN,
                'description' => $input['description'] ?? null,
                'reporter_user_id' => $input['reporter_user_id'] ?? null,
                'reporter_name' => filled($input['reporter_user_id'] ?? null) ? null : ($input['reporter_name'] ?? null),
                'account_id' => $input['account_id'] ?? null,
                'reference_no' => $input['reference_no'] ?? null,
                'created_by' => $user->id,
            ]);
            AuditLogger::record('support.create', $user->conference_id, $user->id, 'support_issue', $issue->id, ['category' => $issue->category]);

            return $issue;
        });

        return response()->json(['issue' => self::row($issue->load(self::RELATIONS))], 201);
    }

    public function show(SupportIssue $issue): JsonResponse
    {
        return response()->json(['issue' => self::row($issue->load(self::RELATIONS))]);
    }

    /**
     * Any of the fields; a field left out is unchanged, null clears an optional one. Any state may
     * follow any other. Resolving needs a resolution (`422 resolution_required`).
     */
    public function update(Request $request, SupportIssue $issue): JsonResponse
    {
        $user = $request->user();
        $input = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'min:3', 'max:200'],
            'category' => ['sometimes', 'required', 'string', Rule::in(SupportIssue::CATEGORIES)],
            'status' => ['sometimes', 'required', 'string', Rule::in(SupportIssue::STATUSES)],
            'resolution' => ['sometimes', 'nullable', 'string', 'max:5000'],
            ...$this->optionalRules($user->conference_id, true),
        ]);
        // Setting one way of naming the reporter clears the other.
        if (filled($input['reporter_user_id'] ?? null)) {
            $input['reporter_name'] = null;
        } elseif (filled($input['reporter_name'] ?? null)) {
            $input['reporter_user_id'] = null;
        }

        $escalated = false;
        DB::transaction(function () use ($issue, $input, $user, &$escalated) {
            $issue = SupportIssue::query()->whereKey($issue->id)->lockForUpdate()->firstOrFail();
            $from = $issue->status;
            $issue->fill(array_intersect_key($input, array_flip(self::FIELDS)));
            if (trim((string) $issue->resolution) === '') {
                $issue->resolution = null;
            }
            if ($issue->status === SupportIssue::RESOLVED && $issue->resolution === null) {
                throw AppException::invalid('resolution_required', 'resolution');
            }
            if ($issue->status !== $from) {
                if ($issue->status === SupportIssue::ESCALATED) {
                    $issue->escalated_at = now();
                    $escalated = true;
                }
                if ($issue->status === SupportIssue::RESOLVED) {
                    $issue->resolved_at = now();
                    $issue->resolved_by = $user->id;
                } elseif ($from === SupportIssue::RESOLVED) {
                    $issue->resolved_at = null;
                    $issue->resolved_by = null;
                }
            }
            $changed = array_values(array_intersect(self::FIELDS, array_keys($issue->getDirty())));
            if ($changed === []) {
                return;
            }
            $issue->save();
            $meta = ['changed' => $changed];
            if (in_array('status', $changed, true)) {
                $meta['status'] = ['from' => $from, 'to' => $issue->status];
            }
            AuditLogger::record('support.update', $user->conference_id, $user->id, 'support_issue', $issue->id, $meta);
        });
        $issue->refresh();
        if ($escalated) {
            // L264.1: OWNER_ALERT_EMAILS, else the system owners' accounts, else this conference's IT admins.
            OwnerAlerts::send(
                new SupportEscalationNotification($issue->id, (string) $issue->title, (string) $issue->category, $issue->conference_id),
                BackupService::itAdmins()->where('conference_id', $issue->conference_id),
            );
        }

        return response()->json(['issue' => self::row($issue->load(self::RELATIONS))]);
    }

    /** @return array<string, list<mixed>> the optional fields, nullable; ids of the caller's conference only */
    private function optionalRules(?int $conferenceId, bool $sometimes = false): array
    {
        $own = fn () => Rule::exists('users', 'id')->where('conference_id', $conferenceId)->whereNull('deleted_at');
        $prefix = $sometimes ? ['sometimes'] : [];

        return [
            'description' => [...$prefix, 'nullable', 'string', 'max:5000'],
            'reporter_user_id' => [...$prefix, 'nullable', 'integer', $own()],
            'reporter_name' => [...$prefix, 'nullable', 'string', 'max:120', 'prohibits:reporter_user_id'],
            'account_id' => [...$prefix, 'nullable', 'integer', $own()],
            'reference_no' => [...$prefix, 'nullable', 'string', 'max:60'],
        ];
    }

    /** @return array<string, mixed> */
    private static function row(SupportIssue $i): array
    {
        $named = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name] : null;

        return [
            'id' => $i->id,
            'title' => $i->title,
            'category' => $i->category,
            'status' => $i->status,
            'description' => $i->description,
            'resolution' => $i->resolution,
            'reporter' => ['user' => $named($i->reporter), 'name' => $i->reporter_user_id === null ? $i->reporter_name : null],
            'account' => $named($i->account),
            'reference_no' => $i->reference_no,
            'created_by' => $named($i->creator),
            'created_at' => $i->created_at?->toIso8601String(),
            'updated_at' => $i->updated_at?->toIso8601String(),
            'escalated_at' => $i->escalated_at?->toIso8601String(),
            'resolved_at' => $i->resolved_at?->toIso8601String(),
            'resolved_by' => $named($i->resolver),
        ];
    }
}
