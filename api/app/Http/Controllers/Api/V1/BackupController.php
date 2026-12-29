<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Models\BackupRestoreTest;
use App\Services\AuditLogger;
use App\Services\BackupService;
use App\Support\ConferenceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Backups (L242, G1): list, run, one backup, the encrypted download (`backups.manage`), and the
 * system owners' restore tests (`system.portal`). The IT admin holds only ciphertext.
 */
class BackupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $backups = Backup::query()->with(['creator:id,name', 'restoreTests' => fn ($q) => $q->orderByDesc('tested_on')->orderByDesc('id')])
            ->latest('id')->paginate(25);

        return response()->json([
            'data' => $backups->getCollection()->map(fn (Backup $b) => self::row($b))->all(),
            'summary' => BackupService::summary(),
            'meta' => ['total' => $backups->total(), 'current_page' => $backups->currentPage(), 'last_page' => $backups->lastPage(), 'per_page' => $backups->perPage()],
        ]);
    }

    public function show(Backup $backup): JsonResponse
    {
        $backup->load(['creator:id,name', 'restoreTests' => fn ($q) => $q->with('tester:id,name')->orderByDesc('tested_on')->orderByDesc('id')]);
        $row = self::row($backup);
        $row['manifest'] = $backup->manifest === null ? null : $row['manifest'] + ['by_table' => (object) ($backup->manifest['by_table'] ?? [])];
        $row['plain_sha256'] = $backup->plain_sha256;
        $row['restore_tests'] = $backup->restoreTests->map(fn (BackupRestoreTest $t) => self::restoreTest($t))->values()->all();

        return response()->json(['backup' => $row]);
    }

    /**
     * Runs at once: the conference database is small enough. A failed run is recorded and answers
     * 503 (no key, no encryption) or 500 with its row's id; 409 while another run is in progress.
     */
    public function store(Request $request): JsonResponse
    {
        $backup = BackupService::run($request->user(), 'manual');
        if ($backup->status !== Backup::SUCCEEDED) {
            $code = (string) $backup->error_code;
            if (in_array($code, ['backup_key_missing', 'encryption_unavailable'], true)) {
                throw new AppException(503, $code, details: ['backup_id' => $backup->id]);
            }
            throw new AppException(500, 'backup_failed', ['error_code' => $code], details: ['backup_id' => $backup->id, 'error_code' => $code]);
        }

        return response()->json(['backup' => self::row($backup->load(['creator:id,name', 'restoreTests']))], 201);
    }

    /** The encrypted file as it is stored; a plaintext backup made before phase 9 is never served (L256.12). */
    public function download(Request $request, Backup $backup): StreamedResponse
    {
        if (! $backup->encrypted) {
            throw AppException::conflict('backup_not_encrypted');
        }
        $path = BackupService::absolutePath($backup);
        if ($backup->status !== Backup::SUCCEEDED || ! is_file($path)) {
            throw AppException::notFound();
        }

        $backup->update(['downloaded_at' => now()]);
        AuditLogger::record('backup.download', $request->user()?->conference_id, $request->user()?->id, 'backup', $backup->id);

        return response()->streamDownload(
            function () use ($path) {
                $in = fopen($path, 'rb');
                fpassthru($in);
                fclose($in);
            },
            (string) $backup->file_name,
            ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store, private'],
        );
    }

    /** L242.5, L256.13: a system owner records that this backup was restored and checked. */
    public function storeRestoreTest(Request $request, Backup $backup): JsonResponse
    {
        $input = $request->validate([
            'tested_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.ConferenceClock::today($request->user()->conference_id)],
            'result' => ['required', 'string', 'in:passed,failed'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($backup->status !== Backup::SUCCEEDED) {
            throw new AppException(409, 'invalid_status', ['status' => (string) $backup->status], details: ['status' => $backup->status]);
        }
        $test = BackupRestoreTest::query()->create([
            'conference_id' => $request->user()->conference_id, 'backup_id' => $backup->id,
            'tested_on' => $input['tested_on'], 'result' => $input['result'], 'notes' => $input['notes'] ?? null,
            'tested_by' => $request->user()->id,
        ]);
        AuditLogger::record('backup.restore_test', $request->user()->conference_id, $request->user()->id, 'backup', $backup->id, [
            'restore_test_id' => $test->id, 'result' => $test->result, 'tested_on' => $input['tested_on'],
        ]);

        return response()->json(['restore_test' => self::restoreTest($test->load('tester:id,name'))], 201);
    }

    /** @return array<string, mixed> */
    public static function row(Backup $b): array
    {
        $last = $b->relationLoaded('restoreTests') ? $b->restoreTests->first() : null;
        $manifest = is_array($b->manifest) ? ['tables' => (int) ($b->manifest['tables'] ?? 0), 'rows' => (int) ($b->manifest['rows'] ?? 0)] : null;

        return [
            'id' => $b->id,
            'status' => $b->status,
            'trigger' => $b->kind,
            'file_name' => $b->file_name,
            'started_at' => $b->started_at?->toIso8601String(),
            'finished_at' => $b->finished_at?->toIso8601String(),
            'duration_ms' => $b->duration_ms,
            'size' => (int) $b->size,
            'sha256' => $b->sha256,
            'encrypted' => (bool) $b->encrypted,
            'error_code' => $b->error_code,
            'manifest' => $manifest,
            'created_by' => $b->creator ? ['id' => $b->creator->id, 'name' => $b->creator->name] : null,
            'downloaded_at' => $b->downloaded_at?->toIso8601String(),
            'last_restore_test' => $last ? BackupService::restoreTestBrief($last) : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function restoreTest(BackupRestoreTest $t): array
    {
        return [
            'id' => $t->id, 'backup_id' => $t->backup_id, 'tested_on' => $t->tested_on?->toDateString(), 'result' => $t->result,
            'notes' => $t->notes, 'by' => $t->tester ? ['id' => $t->tester->id, 'name' => $t->tester->name] : null,
        ];
    }
}
