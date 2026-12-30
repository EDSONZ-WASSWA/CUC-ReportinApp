<?php

namespace App\Http\Controllers\Owner;

use App\Models\Backup;
use App\Models\BackupRestoreTest;
use App\Services\AuditLogger;
use App\Services\BackupService;
use App\Support\ConferenceClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/backups` (L273): every backup and its last restore test; recording a restore test (L242.5) and
 * downloading the sealed file, as the API does them (a plaintext backup is never served).
 */
final class BackupsController extends OwnerController
{
    public function index(Request $request): Response
    {
        return $this->page($request, 'backups', [], 'backups', [
            'title' => __('owner.nav.backups'),
            'rows' => Backup::query()->with(['restoreTests' => fn ($q) => $q->orderByDesc('tested_on')->orderByDesc('id')])
                ->orderByDesc('id')->limit(200)->get(),
            'summary' => BackupService::summary(),
        ]);
    }

    public function show(Request $request, int $backup): Response
    {
        $row = Backup::query()->with(['restoreTests' => fn ($q) => $q->orderByDesc('tested_on')->orderByDesc('id'), 'restoreTests.tester:id,name'])
            ->findOrFail($backup);

        return $this->page($request, 'backups', [], 'backup', [
            'title' => __('owner.backups.title', ['id' => $row->id]),
            'backup' => $row,
            'today' => ConferenceClock::today(),
        ]);
    }

    public function restoreTest(Request $request, int $backup): RedirectResponse|Response
    {
        $row = Backup::query()->findOrFail($backup);

        return $this->attempt(function () use ($request, $row) {
            $input = Validator::make($request->only(['tested_on', 'result', 'notes']), [
                'tested_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.ConferenceClock::today()],
                'result' => ['required', 'string', 'in:passed,failed'],
                'notes' => ['nullable', 'string', 'max:2000'],
            ])->validate();
            if ($row->status !== Backup::SUCCEEDED) {
                return redirect('/backups/'.$row->id)->withErrors(['action' => __('owner.backups.not_succeeded')]);
            }
            $owner = $this->owner();
            // As the API records it (BackupController::storeRestoreTest): under the owner's conference (none).
            $test = BackupRestoreTest::query()->create([
                'conference_id' => $owner->conference_id, 'backup_id' => $row->id,
                'tested_on' => $input['tested_on'], 'result' => $input['result'], 'notes' => $input['notes'] ?? null,
                'tested_by' => $owner->id,
            ]);
            AuditLogger::record('backup.restore_test', $owner->conference_id, $owner->id, 'backup', $row->id, [
                'restore_test_id' => $test->id, 'result' => $test->result, 'tested_on' => $input['tested_on'], 'via' => 'portal',
            ]);

            return redirect('/backups/'.$row->id)->with('status', __('owner.backups.recorded'));
        }, '/backups/'.$row->id);
    }

    public function download(int $backup): Response|RedirectResponse
    {
        $row = Backup::query()->findOrFail($backup);
        if (! $row->encrypted) {
            return redirect('/backups/'.$row->id)->withErrors(['action' => __('cuc.errors.backup_not_encrypted')]);
        }
        $path = BackupService::absolutePath($row);
        abort_if($row->status !== Backup::SUCCEEDED || ! is_file($path), 404);
        $row->update(['downloaded_at' => now()]);
        AuditLogger::record('backup.download', $this->owner()->conference_id, $this->owner()->id, 'backup', $row->id, ['via' => 'portal']);

        return response()->streamDownload(function () use ($path) {
            $in = fopen($path, 'rb');
            fpassthru($in);
            fclose($in);
        }, (string) $row->file_name, ['Content-Type' => 'application/octet-stream']);
    }
}
