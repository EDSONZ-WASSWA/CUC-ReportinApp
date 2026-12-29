<?php

namespace App\Http\Controllers\Owner;

use App\Models\RequestSample;
use App\Support\Observability\RequestLines;
use App\Support\Observability\ReverseLines;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `/requests` (L268.2): the request samples, and the slow queries of the last 14 days. */
final class RequestsController extends OwnerController
{
    public const FILTERS = ['status', 'route', 'user_id', 'request_id', 'client', 'from', 'to', 'before'];

    public function __invoke(Request $request): Response
    {
        $status = in_array($request->query('status'), RequestSample::REASONS, true) ? (string) $request->query('status') : null;
        $route = self::text($request, 'route', 191);
        $userId = self::number($request, 'user_id');
        $requestId = self::text($request, 'request_id', 12);
        $client = in_array($request->query('client'), ['web', 'ios', 'android'], true) ? (string) $request->query('client') : null;
        $from = self::day($request, 'from');
        $to = self::day($request, 'to');
        $before = self::number($request, 'before');

        $rows = RequestSample::query()
            ->when($status !== null, fn ($q) => $q->where('reason', $status))
            ->when($route !== null, fn ($q) => $q->where('route', 'like', '%'.addcslashes($route, '%_\\').'%'))
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->when($requestId !== null, fn ($q) => $q->where('request_id', strtoupper($requestId)))
            ->when($client !== null, fn ($q) => $q->where('client', $client))
            ->when($from !== null, fn ($q) => $q->where('at', '>=', $from->startOfDay()))
            ->when($to !== null, fn ($q) => $q->where('at', '<', $to->startOfDay()->addDay()))
            ->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(self::PER_PAGE + 1)->get();
        $older = $rows->count() > self::PER_PAGE ? $rows->slice(0, self::PER_PAGE)->last()?->id : null;

        return $this->page($request, 'requests', self::FILTERS, 'requests', [
            'title' => __('owner.nav.requests'),
            'rows' => $rows->take(self::PER_PAGE),
            'older' => $older,
            'slow' => self::slowQueries(),
        ]);
    }

    /** @return list<array<string, mixed>> the newest 100 slow queries of the last 14 days */
    private static function slowQueries(): array
    {
        $out = [];
        $now = CarbonImmutable::now();
        for ($i = 0; $i < 14 && count($out) < self::PER_PAGE; $i++) {
            foreach (ReverseLines::read(RequestLines::pathFor($now->subDays($i), RequestLines::SLOW_PREFIX)) as $raw) {
                $line = json_decode($raw, true);
                if (is_array($line)) {
                    $out[] = $line;
                }
                if (count($out) >= self::PER_PAGE) {
                    break;
                }
            }
        }

        return $out;
    }

    private static function day(Request $request, string $key): ?CarbonImmutable
    {
        $value = $request->query($key);

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? CarbonImmutable::parse($value, 'UTC') : null;
    }
}
