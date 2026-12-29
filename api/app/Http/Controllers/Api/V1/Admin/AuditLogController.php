<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Exports\AuditLogExport;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\AuditLogger;
use App\Services\AuditReader;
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
    public const REDACTED = AuditReader::REDACTED;

    public function index(Request $request): JsonResponse
    {
        $input = $this->filters($request);
        $page = $this->query($request, $input)->with('user:id,name')
            ->paginate((int) ($input['per_page'] ?? 50));
        $rows = AuditReader::rows($request->user(), $page->getCollection());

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
        $conferenceId = AuditReader::scope($request->user(), $input);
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
            foreach (AuditReader::rows($user, $chunk) as $row) {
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
        $conferenceId = AuditReader::scope($request->user(), $input);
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

    /** The audit log's free-text redaction (L243.3), kept here for its callers; AuditReader does it. */
    public static function redact(AuditLog $a, array $readable): array
    {
        return AuditReader::redact($a, $readable);
    }
}
