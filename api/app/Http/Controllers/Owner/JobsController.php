<?php

namespace App\Http\Controllers\Owner;

use App\Services\AuditLogger;
use App\Support\Logging\MaskSensitive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/jobs` (L274.2): failed jobs with their id, queue, job name, time and the first line of their
 * error, masked; never the payload. Retry and Forget each behind a confirm page, audited.
 */
final class JobsController extends OwnerController
{
    public function index(Request $request): Response
    {
        $rows = DB::table((string) config('queue.failed.table', 'failed_jobs'))->orderByDesc('failed_at')->orderByDesc('id')
            ->limit(200)->get(['uuid', 'queue', 'payload', 'exception', 'failed_at']);

        return $this->page($request, 'jobs', [], 'jobs', [
            'title' => __('owner.nav.jobs'),
            'rows' => $rows->map(fn ($r) => self::brief($r))->all(),
        ]);
    }

    public function confirm(Request $request, string $uuid): Response
    {
        $row = self::find($uuid);
        $action = $request->query('action') === 'forget' ? 'forget' : 'retry';

        return $this->page($request, 'jobs', [], 'job-confirm', ['title' => __('owner.jobs.confirm_title'), 'job' => self::brief($row), 'action' => $action],
            ['confirm' => $action]);
    }

    public function retry(string $uuid): RedirectResponse
    {
        $job = self::brief(self::find($uuid));
        Artisan::call('queue:retry', ['id' => [$job['uuid']]]);
        AuditLogger::record('portal.job_retry', null, $this->owner()->id, 'failed_job', $job['uuid'], ['job' => $job['name']]);

        return redirect('/jobs')->with('status', __('owner.jobs.retried'));
    }

    public function forget(string $uuid): RedirectResponse
    {
        $job = self::brief(self::find($uuid));
        Artisan::call('queue:forget', ['id' => $job['uuid']]);
        AuditLogger::record('portal.job_forget', null, $this->owner()->id, 'failed_job', $job['uuid'], ['job' => $job['name']]);

        return redirect('/jobs')->with('status', __('owner.jobs.forgotten'));
    }

    private static function find(string $uuid): object
    {
        $row = DB::table((string) config('queue.failed.table', 'failed_jobs'))->where('uuid', $uuid)->first(['uuid', 'queue', 'payload', 'exception', 'failed_at']);
        abort_if($row === null, 404);

        return $row;
    }

    /**
     * The job's class name from its payload (never the payload itself) and the error's first line, masked.
     *
     * @return array{uuid: string, queue: string, name: string, failed_at: string, error: string}
     */
    public static function brief(object $row): array
    {
        $payload = json_decode((string) $row->payload, true);
        $name = is_array($payload) ? (string) ($payload['displayName'] ?? $payload['job'] ?? '') : '';
        $first = strtok((string) $row->exception, "\n");

        return [
            'uuid' => (string) $row->uuid,
            'queue' => (string) $row->queue,
            'name' => preg_match('/^[A-Za-z0-9_\\\\@:.-]{1,200}$/', $name) === 1 ? $name : '(unknown)',
            'failed_at' => (string) $row->failed_at,
            'error' => mb_substr(self::summary($first === false ? '' : $first), 0, 300),
        ];
    }

    /**
     * L283.1: an error's first line without its values, whatever the pattern mask would miss. A
     * database error reads as its class, SQLSTATE and driver code; any other line keeps its class
     * and words, with every quoted literal replaced by `[value]` and its ` in <path>:<line>` tail
     * removed. The mask runs after that.
     */
    public static function summary(string $line): string
    {
        $line = trim($line);
        $class = preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)(?::|\s|$)/', $line, $m) === 1 ? $m[1] : '';
        if (str_contains($line, 'SQLSTATE[')) {
            $state = preg_match('/SQLSTATE\[([0-9A-Za-z]{1,5})\]/', $line, $s) === 1 ? $s[1] : '-';
            // `SQLSTATE[23000]: Integrity constraint violation: 1062 …` or `SQLSTATE[HY000] [2002] …`.
            $driver = preg_match('/SQLSTATE\[[0-9A-Za-z]{1,5}\](?::[^:]*:\s*|\s*\[)(\d{1,6})\b/', $line, $d) === 1 ? $d[1] : '-';

            return trim(($class !== '' ? $class.': ' : '').'SQLSTATE['.$state.'] driver code '.$driver);
        }
        // PHP's `Class: message in /path/File.php:12` (or `in D:\path\File.php:12`).
        $line = (string) preg_replace('/\s+in\s+(?:[A-Za-z]:)?[\\\\\/].*:\d+\s*$/', '', $line);
        $line = (string) preg_replace(['/\'(?:[^\'\\\\]|\\\\.)*\'/s', '/"(?:[^"\\\\]|\\\\.)*"/s'], '[value]', $line);
        // A number of three digits or more among the words is a value too: an amount the mask,
        // which hides runs of six digits or more, would let through.
        $line = (string) preg_replace('/(?<![\w.])\d{3,}(?:[.,]\d+)*(?!\w)/', '[value]', $line);

        return MaskSensitive::text($line);
    }
}
