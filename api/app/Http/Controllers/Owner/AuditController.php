<?php

namespace App\Http\Controllers\Owner;

use App\Models\AuditLog;
use App\Models\Conference;
use App\Services\AuditReader;
use App\Support\AuditCategories;
use App\Support\ConferenceClock;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/audit` (L271.1): the audit log of every conference through AuditReader, with the phase 9
 * redaction and filters, and presets. Who viewed giving and when, never the giving.
 */
final class AuditController extends OwnerController
{
    public const FILTERS = ['conference_id', 'user_id', 'action', 'category', 'subject_type', 'subject_id', 'ip', 'from', 'to', 'preset', 'page'];

    private const PER = 50;

    /** Preset => [category or action prefix, is an action]. */
    public const PRESETS = [
        'sign_ins' => ['auth.login', true],
        'failed_sign_ins' => ['auth.login_failed', true],
        'locked' => ['auth.lockout', true],
        'interventions' => ['interventions', false],
        'giving_views' => ['giving_views', false],
    ];

    public function __invoke(Request $request): Response
    {
        $preset = array_key_exists((string) $request->query('preset'), self::PRESETS) ? (string) $request->query('preset') : null;
        $category = in_array($request->query('category'), AuditCategories::CATEGORIES, true) ? (string) $request->query('category') : null;
        $action = self::text($request, 'action', 64);
        if ($preset !== null) {
            [$value, $isAction] = self::PRESETS[$preset];
            if ($isAction) {
                $action = $value;
            } else {
                $category = $value;
            }
        }
        $conferenceId = self::number($request, 'conference_id');
        $userId = self::number($request, 'user_id');
        $subjectType = self::text($request, 'subject_type', 64);
        $subjectId = self::text($request, 'subject_id', 64);
        $ip = self::text($request, 'ip', 45);
        $from = self::day($request, 'from');
        $to = self::day($request, 'to');
        $page = max(1, (int) (self::number($request, 'page') ?? 1));

        $query = AuditLog::query()
            ->when($conferenceId !== null, fn (Builder $q) => $q->where('conference_id', $conferenceId))
            ->when($userId !== null, fn (Builder $q) => $q->where('user_id', $userId))
            ->when($action !== null, fn (Builder $q) => $q->where('action', 'like', Like::escape($action).'%'))
            ->when($subjectType !== null, fn (Builder $q) => $q->where('subject_type', $subjectType))
            ->when($subjectId !== null, fn (Builder $q) => $q->where('subject_id', $subjectId))
            ->when($ip !== null, fn (Builder $q) => $q->where('ip', $ip))
            ->when($from !== null, fn (Builder $q) => $q->where('created_at', '>=', ConferenceClock::parse($from, $conferenceId)->startOfDay()->utc()))
            ->when($to !== null, fn (Builder $q) => $q->where('created_at', '<', ConferenceClock::parse($to, $conferenceId)->startOfDay()->addDay()->utc()))
            ->orderByDesc('id');
        if ($category !== null) {
            AuditCategories::apply($query, $category);
        }
        $entries = $query->with('user:id,name')->offset(($page - 1) * self::PER)->limit(self::PER + 1)->get();
        $more = $entries->count() > self::PER;
        $entries = $entries->take(self::PER);

        return $this->page($request, 'audit', self::FILTERS, 'audit', [
            'title' => __('owner.nav.audit'),
            'rows' => AuditReader::rows($this->owner(), $entries),
            'pageNumber' => $page,
            'more' => $more,
            'categories' => AuditCategories::CATEGORIES,
            'presets' => array_keys(self::PRESETS),
            'conferences' => Conference::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    private static function day(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
