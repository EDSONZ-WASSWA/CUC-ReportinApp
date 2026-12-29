<?php

namespace App\Http\Controllers\Owner;

use App\Services\Owner\LogReader;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `/logs` (L269.4): the daily application logs, newest first, masked, 100 a page. */
final class LogsController extends OwnerController
{
    public const FILTERS = ['from', 'to', 'level', 'user_id', 'route', 'request_id', 'screen', 'q', 'before'];

    public function __invoke(Request $request): Response
    {
        $filters = [
            'from' => self::date($request, 'from'),
            'to' => self::date($request, 'to'),
            'level' => in_array($request->query('level'), LogReader::LEVELS, true) ? (string) $request->query('level') : null,
            'user_id' => self::number($request, 'user_id'),
            'route' => self::text($request, 'route', 191),
            'request_id' => self::text($request, 'request_id', 12),
            'screen' => self::text($request, 'screen', 100),
            'q' => self::text($request, 'q', 200),
        ];
        $before = self::text($request, 'before', 40);
        $result = LogReader::page($filters, $before, self::PER_PAGE);

        return $this->page($request, 'logs', self::FILTERS, 'logs', [
            'title' => __('owner.nav.logs'),
            'filters' => $filters,
            'lines' => $result['lines'],
            'older' => $result['older'],
            'levels' => LogReader::LEVELS,
        ]);
    }

    private static function date(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
