<?php

namespace App\Services\Forms;

use App\Exceptions\AppException;
use App\Models\FormRequest;
use App\Models\FormRequestFile;
use App\Models\FormVersion;
use App\Models\Posting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A unit's requests to the IT admin (B5; D4, L142, L155): made by the owner unit, accepted or
 * declined by the IT admin, withdrawn by the unit, with paper scans attached. Every step is audited
 * as `form_request.*` with the status before and after; nothing is ever deleted (a file is soft
 * deleted and its stored copy kept).
 */
final class FormRequests
{
    /** The attachment limit (AttachmentController::MAX_KB): 5 MB a file. */
    public const MAX_KB = 5120;

    /** At most this many files on one request (design section 1.1, M4). */
    public const MAX_FILES = 10;

    /** At most this many stored copies on one request, removed files included (they stay on disk). */
    public const MAX_STORED = 20;

    /** The content types a scan may have and the extension each is stored with. */
    public const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    /** Statuses a file may be added in. */
    public const FILES_OPEN = [FormRequest::OPEN, FormRequest::BUILDING];

    /** Statuses the unit may withdraw from. */
    public const WITHDRAWABLE = [FormRequest::OPEN, FormRequest::BUILDING, FormRequest::IN_REVIEW, FormRequest::APPROVED];

    /** Statuses the IT admin may decline from. */
    public const DECLINABLE = [FormRequest::OPEN, FormRequest::BUILDING];

    /** May the user act for the unit: holds forms.request, is no IT admin or system owner, and is posted there now. */
    public static function isUnitMember(User $user, int $unitId): bool
    {
        return $user->hasPermissionTo('forms.request') && ! $user->holdsAdminRole()
            && $user->currentUnitIds()->contains($unitId);
    }

    /** One status change, audited with before and after; `extra` adds decision fields. */
    public static function move(FormRequest $request, string $to, User $by, string $action, array $extra = [], array $meta = []): FormRequest
    {
        return DB::transaction(function () use ($request, $to, $by, $action, $extra, $meta) {
            $before = $request->status;
            $request->update(['status' => $to] + $extra);
            AuditLogger::record($action, $request->conference_id, $by->id, 'form_request', $request->id, [
                'before' => ['status' => $before], 'after' => ['status' => $to],
            ] + $meta);

            return $request;
        });
    }

    /**
     * A status change a form step makes on its linked request (a version created, submitted,
     * approved, sent back to draft or published; a retirement; a ticks change): audited as
     * `form_request.status` with before, after and the step (`cause`). `extra` adds columns. No
     * audit row when the status stays the same.
     */
    public static function follow(FormRequest $request, string $to, User $by, string $cause, array $extra = []): FormRequest
    {
        if ($request->status === $to) {
            if ($extra !== []) {
                $request->update($extra);
            }

            return $request;
        }

        return self::move($request, $to, $by, 'form_request.status', $extra, ['cause' => $cause]);
    }

    /** The unit withdraws its request; a linked version in review goes back to draft. */
    public static function withdraw(FormRequest $request, User $by): FormRequest
    {
        if (! in_array($request->status, self::WITHDRAWABLE, true)) {
            throw AppException::conflict('request_closed');
        }

        return DB::transaction(function () use ($request, $by) {
            // Locked in the order publish takes them (the version, then the request), and read
            // afresh: a version published meanwhile is no longer unpublished, and a request it
            // closed is no longer withdrawable.
            $linked = FormVersion::query()->where('request_id', $request->id)->whereNull('published_at')
                ->where('state', FormVersion::STATE_IN_REVIEW)->lockForUpdate()->get();
            $request = FormRequest::query()->whereKey($request->id)->lockForUpdate()->first() ?? throw AppException::notFound();
            if (! in_array($request->status, self::WITHDRAWABLE, true)) {
                throw AppException::conflict('request_closed');
            }
            foreach ($linked as $version) {
                $version->update(['state' => FormVersion::STATE_DRAFT]);
                AuditLogger::record('form.review.withdraw', $request->conference_id, $by->id, 'form', $version->form_id, [
                    'version' => $version->version, 'checksum' => $version->checksum,
                    'before' => ['state' => FormVersion::STATE_IN_REVIEW], 'after' => ['state' => FormVersion::STATE_DRAFT],
                    'request_id' => $request->id,
                ]);
            }

            return self::move($request, FormRequest::WITHDRAWN, $by, 'form_request.withdraw');
        });
    }

    /** A paper scan: stored privately under the request, with its SHA-256. */
    public static function addFile(FormRequest $request, UploadedFile $file, User $by): FormRequestFile
    {
        return DB::transaction(function () use ($request, $file, $by) {
            // Count under a lock on the request so two uploads cannot both be the tenth.
            FormRequest::query()->whereKey($request->id)->lockForUpdate()->first();
            // Removed files stay on disk (nothing is deleted), so they count towards a second cap.
            $files = FormRequestFile::query()->withTrashed()->where('form_request_id', $request->id)
                ->selectRaw('count(*) as stored, sum(case when deleted_at is null then 1 else 0 end) as live')->first();
            if ((int) $files->live >= self::MAX_FILES || (int) $files->stored >= self::MAX_STORED) {
                throw AppException::invalid('too_many_files', 'file');
            }
            // The stored name's extension comes from the checked content type, never from the
            // client's file name (a PDF called x.php is stored as .pdf).
            $mime = (string) $file->getMimeType();
            $extension = self::EXTENSIONS[$mime] ?? throw AppException::invalid('validation_failed', 'file');
            $path = 'form-requests/'.$request->id.'/'.Str::uuid().'.'.$extension;
            Storage::put($path, $file->getContent());
            $checksum = hash_file('sha256', $file->getRealPath());
            $row = FormRequestFile::query()->create([
                'form_request_id' => $request->id,
                'name' => self::cleanName($file->getClientOriginalName(), $extension),
                'path' => $path,
                'mime' => $mime,
                'size' => (int) $file->getSize(),
                'checksum' => $checksum,
                'uploaded_by' => $by->id,
            ]);
            AuditLogger::record('form_request.file_add', $request->conference_id, $by->id, 'form_request', $request->id, [
                'before' => ['status' => $request->status], 'after' => ['status' => $request->status],
                'file' => ['name' => $row->name, 'checksum' => $checksum],
            ]);

            return $row;
        });
    }

    /** A soft delete: the row and the stored copy stay (D45, nothing is deleted). */
    public static function removeFile(FormRequest $request, FormRequestFile $file, User $by): void
    {
        DB::transaction(function () use ($request, $file, $by) {
            $file->delete();
            AuditLogger::record('form_request.file_remove', $request->conference_id, $by->id, 'form_request', $request->id, [
                'before' => ['status' => $request->status], 'after' => ['status' => $request->status],
                'file' => ['name' => $file->name, 'checksum' => $file->checksum],
            ]);
        });
    }

    /** Approved users with a current posting in the unit (who hears a decision on its request). */
    public static function unitMembers(int $unitId): Collection
    {
        return User::query()->where('status', 'approved')
            ->whereHas('postings', fn (Builder $q) => $q->current()->where('post_type', Posting::TYPE_UNIT)->where('department_id', $unitId))
            ->get();
    }

    /** The IT admins hear of a new request. */
    public static function notifyMade(FormRequest $request): void
    {
        NotificationService::notify(FormReviewFlow::itAdmins((int) $request->conference_id), $request->conference_id, 'form_request_made', [
            'title' => $request->title, 'unit' => $request->unit?->name ?? '', 'kind' => $request->kind,
        ], ['request_id' => $request->id]);
    }

    /** The requesting unit hears the IT admin's decision. */
    public static function notifyDecided(FormRequest $request, string $decision): void
    {
        NotificationService::notify(self::unitMembers((int) $request->unit_id), $request->conference_id, 'form_request_decided', [
            'title' => $request->title, 'decision' => $decision, 'note' => (string) $request->decision_note,
        ], ['request_id' => $request->id, 'decision' => $decision]);
    }

    /** The uploaded name without a path or control characters, at most 255 characters. */
    private static function cleanName(string $name, string $extension): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', basename(str_replace('\\', '/', $name))));

        return mb_substr($name !== '' ? $name : 'scan.'.$extension, 0, 255);
    }
}
