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

        return $this->view('job-confirm', ['page' => 'jobs', 'title' => __('owner.jobs.confirm_title'), 'job' => self::brief($row), 'action' => $action]);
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
            'error' => mb_substr(MaskSensitive::text($first === false ? '' : $first), 0, 300),
        ];
    }
}
