<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Services\AuditLogger;
use App\Services\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Backup list/run/download — perm backups.manage (route group). */
class BackupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $backups = Backup::query()->latest('id')->paginate(25);

        return response()->json([
            'data' => $backups->getCollection()->map(fn (Backup $b) => [
                'id' => $b->id,
                'path' => $b->path,
                'size' => $b->size,
                'created_by' => $b->created_by,
                'created_at' => $b->created_at?->toIso8601String(),
                'downloaded_at' => $b->downloaded_at?->toIso8601String(),
            ])->all(),
            'meta' => ['total' => $backups->total(), 'current_page' => $backups->currentPage(), 'last_page' => $backups->lastPage()],
        ]);
    }

    /** Runs synchronously — the conference DB is small enough (documented in DECISIONS). */
    public function store(Request $request): JsonResponse
    {
        $backup = BackupService::run($request->user());
        AuditLogger::record('backup.run', $request->user()?->conference_id, $request->user()?->id, 'backup', $backup->id);

        return response()->json(['backup' => [
            'id' => $backup->id,
            'path' => $backup->path,
            'size' => $backup->size,
            'created_at' => $backup->created_at?->toIso8601String(),
        ]], 201);
    }

    public function download(Request $request, Backup $backup): StreamedResponse
    {
        $path = BackupService::absolutePath($backup);
        abort_unless(is_file($path), 404, 'Backup file is missing from storage.');

        $backup->update(['downloaded_at' => now()]);
        AuditLogger::record('backup.download', $request->user()?->conference_id, $request->user()?->id, 'backup', $backup->id);

        return response()->streamDownload(
            function () use ($path) {
                $in = fopen($path, 'rb');
                fpassthru($in);
                fclose($in);
            },
            basename($path),
            ['Content-Type' => 'application/gzip'],
        );
    }
}
