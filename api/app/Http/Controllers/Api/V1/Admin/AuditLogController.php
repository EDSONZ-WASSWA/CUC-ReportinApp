<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Exports\AuditLogExport;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Services\ReportScope;
use App\Support\Access;
use App\Support\AuditCategories;
use App\Support\ConferenceClock;
use App\Support\CurrentConference;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The audit log (L243, G5): scoped to the caller's conference (system owners see every conference),
 * filtered by person, action, category, subject, IP and dates, exported to Excel (itself audited).
 * No report content for non-recipients (L243.3, L256.14): the free-text note or reason of a report
 * action comes back `null`, its key listed in `redacted`, unless the reader can open that report.
 */
class AuditLogController extends Controller
{
    public const EXPORT_MAX = 10000;

    /** Report actions whose free text is hidden from readers who do not receive the report. */
    public const REDACTED = [
        'submission.return' => ['note', 'reason'],
        'submission.review_requested' => ['note', 'reason'],
        'submission.edit' => ['note', 'reason'],
        'edit_request.create' => ['note', 'reason'],
    ];

    public function index(Request $request): JsonResponse
    {
        $input = $this->filters($request);
        $page = $this->query($request, $input)->with('user:id,name')
            ->paginate((int) ($input['per_page'] ?? 50));
        $rows = $this->rows($request->user(), $page->getCollection());

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ],
        ]);
    }

    /** The filter menus: the categories, and the actions found in the caller's scope. */
    public function actions(Request $request): JsonResponse
    {
        $input = $request->validate(['conference_id' => ['nullable', 'integer']]);
        $conferenceId = $this->scopeConference($request, $input);
        $actions = Cache::remember('audit-actions:'.($conferenceId ?? 'all'), 600, fn () => AuditLog::query()
            ->when($conferenceId !== null, fn (Builder $q) => $q->where('conference_id', $conferenceId))
            ->distinct()->orderBy('action')->pluck('action')->all());

        return response()->json([
            'categories' => AuditCategories::CATEGORIES,
            'actions' => array_map(fn (string $a) => ['action' => $a, 'category' => AuditCategories::of($a)], $actions),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $input = $this->filters($request);
        $query = $this->query($request, $input);
        $total = (clone $query)->count();
        if ($total > self::EXPORT_MAX) {
            throw new AppException(422, 'export_too_large', ['total' => $total, 'max' => self::EXPORT_MAX],
                details: ['total' => $total, 'max' => self::EXPORT_MAX]);
        }
        $user = $request->user();
        $rows = [];
        // Newest first, like the screen.
        $query->with('user:id,name')->chunkByIdDesc(500, function (Collection $chunk) use ($user, &$rows) {
            foreach ($this->rows($user, $chunk) as $row) {
                $rows[] = $row;
            }
        }, 'id');
        $filters = array_filter(array_diff_key($input, array_flip(['page', 'per_page'])), fn ($v) => $v !== null && $v !== '');
        AuditLogger::record('audit.export', $user->conference_id ?? app(CurrentConference::class)->id(), $user->id, null, null, [
            'filters' => (object) $filters, 'rows' => count($rows),
        ]);

        return Excel::download(new AuditLogExport($rows, $user->conference_id), 'audit-log.xlsx');
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return $request->validate([
            'conference_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:64'],
            'category' => ['nullable', 'string', Rule::in(AuditCategories::CATEGORIES)],
            'subject_type' => ['nullable', 'string', 'max:64'],
            'subject_id' => ['nullable', 'string', 'max:64'],
            'ip' => ['nullable', 'string', 'max:45'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
    }

    /** @param  array<string, mixed>  $input */
    private function query(Request $request, array $input): Builder
    {
        $conferenceId = $this->scopeConference($request, $input);
        // Dates are the conference's calendar days (D82); times are stored in UTC.
        $zoneOf = $conferenceId ?? $request->user()->conference_id;
        $query = AuditLog::query()
            ->when($conferenceId !== null, fn (Builder $q) => $q->where('conference_id', $conferenceId))
            ->when(isset($input['user_id']), fn (Builder $q) => $q->where('user_id', (int) $input['user_id']))
            ->when(filled($input['action'] ?? null), fn (Builder $q) => $q->where('action', 'like', Like::escape((string) $input['action']).'%'))
            ->when(filled($input['subject_type'] ?? null), fn (Builder $q) => $q->where('subject_type', (string) $input['subject_type']))
            ->when(filled($input['subject_id'] ?? null), fn (Builder $q) => $q->where('subject_id', (string) $input['subject_id']))
            ->when(filled($input['ip'] ?? null), fn (Builder $q) => $q->where('ip', (string) $input['ip']))
            ->when(filled($input['from'] ?? null), fn (Builder $q) => $q->where('created_at', '>=',
                ConferenceClock::parse((string) $input['from'], $zoneOf)->startOfDay()->utc()))
            ->when(filled($input['to'] ?? null), fn (Builder $q) => $q->where('created_at', '<',
                ConferenceClock::parse((string) $input['to'], $zoneOf)->startOfDay()->addDay()->utc()))
            ->orderByDesc('id');
        if (filled($input['category'] ?? null)) {
            AuditCategories::apply($query, (string) $input['category']);
        }

        return $query;
    }

    /**
     * The caller's conference; a system owner sees every conference (null), or one with
     * `conference_id`. Anyone else asking for another conference is refused.
     *
     * @param  array<string, mixed>  $input
     */
    private function scopeConference(Request $request, array $input): ?int
    {
        $user = $request->user();
        $asked = isset($input['conference_id']) ? (int) $input['conference_id'] : null;
        if (in_array(Access::SYSTEM_OWNER, SecondStep::roleNames($user), true)) {
            return $asked;
        }
        if ($asked !== null && $asked !== (int) $user->conference_id) {
            throw AppException::forbidden();
        }

        return (int) $user->conference_id;
    }

    /**
     * @param  Collection<int, AuditLog>  $entries
     * @return list<array<string, mixed>>
     */
    private function rows(User $reader, Collection $entries): array
    {
        $readable = $this->readableSubmissions($reader, $entries);

        return $entries->map(function (AuditLog $a) use ($readable) {
            [$meta, $redacted] = self::redact($a, $readable);

            return [
                'id' => $a->id,
                'at' => $a->created_at?->toIso8601String(),
                'action' => $a->action,
                'category' => AuditCategories::of($a->action),
                'user' => $a->user ? ['id' => $a->user->id, 'name' => $a->user->name] : null,
                'subject' => ['type' => $a->subject_type, 'id' => $a->subject_id],
                'ip' => $a->ip,
                'user_agent' => $a->user_agent,
                'meta' => $meta,
                'redacted' => $redacted,
            ];
        })->values()->all();
    }

    /**
     * The reports, among the entries' redactable ones, the reader can open (ReportScope, the same
     * rule as viewing the report). One query per page.
     *
     * @param  Collection<int, AuditLog>  $entries
     * @return array<int, true>
     */
    private function readableSubmissions(User $reader, Collection $entries): array
    {
        $ids = $entries->map(fn (AuditLog $a) => self::submissionOf($a))->filter()->unique()->values();
        if ($ids->isEmpty() || $reader->conference_id === null) {
            return [];
        }

        return ReportScope::submissionsQuery($reader)->whereIn('submissions.id', $ids)->pluck('submissions.id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    private static function submissionOf(AuditLog $a): ?int
    {
        if (! isset(self::REDACTED[$a->action])) {
            return null;
        }
        if ($a->subject_type === 'submission') {
            return (int) $a->subject_id;
        }
        $id = $a->meta['submission_id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * @param  array<int, true>  $readable
     * @return array{0: mixed, 1: list<string>}
     */
    public static function redact(AuditLog $a, array $readable): array
    {
        $meta = $a->meta;
        $keys = self::REDACTED[$a->action] ?? [];
        if ($keys === [] || ! is_array($meta)) {
            return [$meta, []];
        }
        $submission = self::submissionOf($a);
        if ($submission !== null && isset($readable[$submission])) {
            return [$meta, []];
        }
        $hidden = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $meta)) {
                $meta[$key] = null;
                $hidden[] = $key;
            }
        }

        return [$meta, $hidden];
    }
}
