<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AppNotification;
use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Services\AnnouncementAudience;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Services\Structure\StructureTimeline;
use App\Support\ConferenceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Announcements (publish → in-app notification + push to the resolved audience) and manual
 * reminders for unsubmitted reports (deduped once per day).
 */
class CommsAdminController extends Controller
{
    /**
     * The Sent list (G1): a sender's own announcements; a moderator's (the IT admin) every author's.
     * The raw audience and the stored file path are never sent.
     */
    public function announcements(Request $request): JsonResponse
    {
        $user = $request->user();
        Gate::forUser($user)->authorize('viewAny', Announcement::class);
        $page = Announcement::query()->with('author:id,name')->withCount('reads')
            ->when(! Gate::forUser($user)->allows('viewAll', Announcement::class), fn ($q) => $q->where('author_id', $user->id))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(25);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Announcement $a) => $this->present($a, $user))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function storeAnnouncement(Request $request): JsonResponse
    {
        Gate::forUser($request->user())->authorize('create', Announcement::class);
        $input = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
            // L200: one of the four audiences (D40); the old JSON audience is no longer written.
            'audience_kind' => ['required', 'string', 'in:'.implode(',', AnnouncementAudience::KINDS)],
            'audience' => ['prohibited'],
            'publish' => ['nullable', 'boolean'],
            'attachment' => self::ATTACHMENT_RULES,
        ]);

        $announcement = Announcement::create([
            'conference_id' => $request->user()->conference_id,
            'author_id' => $request->user()->id,
            'title' => $input['title'],
            'body' => $input['body'],
            'audience' => [],
            'audience_kind' => $input['audience_kind'],
            'published_at' => ($input['publish'] ?? true) ? now() : null,
            ...$this->storedAttachment($request),
        ]);

        if ($announcement->published_at) {
            $this->deliver($announcement);
        }
        AuditLogger::record('announcement.create', $announcement->conference_id, $request->user()->id, 'announcement', $announcement->id, [
            'published' => (bool) $announcement->published_at, 'audience_kind' => $announcement->audience_kind,
        ]);

        return response()->json(['announcement' => $this->present($announcement->fresh(['author:id,name']), $request->user())], 201);
    }

    public function publishAnnouncement(Request $request, Announcement $announcement): JsonResponse
    {
        $this->manageable($request, $announcement); // G2: the author or a moderator
        if ($announcement->published_at !== null) {
            throw AppException::invalid('already_published');
        }
        if ($announcement->hidden_at !== null) {
            throw AppException::invalid('announcement_hidden');
        }
        $announcement->update(['published_at' => now()]);
        $this->deliver($announcement);
        AuditLogger::record('announcement.publish', $announcement->conference_id, $request->user()->id, 'announcement', $announcement->id);

        return response()->json(['announcement' => $this->present($announcement, $request->user())]);
    }

    /**
     * Edit (L200): title, body, the audience while a draft, the attachment. A published one is
     * marked edited, and its notifications take the new title and body (G5).
     */
    public function updateAnnouncement(Request $request, Announcement $announcement): JsonResponse
    {
        $this->manageable($request, $announcement);
        $input = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'body' => ['sometimes', 'required', 'string', 'max:5000'],
            'audience_kind' => ['sometimes', 'required', 'string', 'in:'.implode(',', AnnouncementAudience::KINDS)],
            'attachment' => self::ATTACHMENT_RULES,
            'remove_attachment' => ['nullable', 'boolean'],
        ]);
        $published = $announcement->published_at !== null;
        if (isset($input['audience_kind']) && $input['audience_kind'] !== $announcement->audience_kind && $published) {
            throw AppException::invalid('audience_locked', 'audience_kind');
        }
        $changes = array_intersect_key($input, array_flip(['title', 'body', 'audience_kind']));
        if ($request->hasFile('attachment')) {
            $changes += $this->storedAttachment($request);
        } elseif ($request->boolean('remove_attachment')) {
            $changes += ['attachment_path' => null, 'attachment_name' => null, 'attachment_mime' => null, 'attachment_size' => null];
        }
        $announcement->fill($changes);
        $fields = array_keys($announcement->getDirty());
        if ($fields !== []) {
            if ($published) {
                $announcement->fill(['edited_at' => now(), 'edited_by' => $request->user()->id]);
            }
            $announcement->save();
            if (array_intersect($fields, ['title', 'body']) !== []) {
                $this->rewriteNotifications($announcement);
            }
            AuditLogger::record('announcement.update', $announcement->conference_id, $request->user()->id, 'announcement', $announcement->id, ['fields' => $fields]);
        }

        return response()->json(['announcement' => $this->present($announcement->fresh(['author:id,name']), $request->user())]);
    }

    /** Hide for every recipient (L200): its notifications are withdrawn (G5). */
    public function hideAnnouncement(Request $request, Announcement $announcement): JsonResponse
    {
        $this->manageable($request, $announcement);
        $announcement->update(['hidden_at' => now(), 'hidden_by' => $request->user()->id]);
        AppNotification::query()->where('announcement_id', $announcement->id)->delete();
        AuditLogger::record('announcement.hide', $announcement->conference_id, $request->user()->id, 'announcement', $announcement->id);

        return response()->json(['ok' => true, 'announcement' => $this->present($announcement, $request->user())]);
    }

    /** Unhide: the notifications hide withdrew come back, their read marks kept (G5). */
    public function unhideAnnouncement(Request $request, Announcement $announcement): JsonResponse
    {
        $this->manageable($request, $announcement);
        $announcement->update(['hidden_at' => null, 'hidden_by' => null]);
        AppNotification::onlyTrashed()->where('announcement_id', $announcement->id)->restore();
        AuditLogger::record('announcement.unhide', $announcement->conference_id, $request->user()->id, 'announcement', $announcement->id);

        return response()->json(['ok' => true, 'announcement' => $this->present($announcement, $request->user())]);
    }

    /** Soft delete; its notifications are withdrawn for good (G5). */
    public function destroyAnnouncement(Request $request, Announcement $announcement): JsonResponse
    {
        $this->manageable($request, $announcement);
        $announcement->delete();
        AppNotification::query()->where('announcement_id', $announcement->id)->delete();
        AuditLogger::record('announcement.delete', $announcement->conference_id, $request->user()->id, 'announcement', $announcement->id);

        return response()->json(['ok' => true]);
    }

    /**
     * The author or a moderator manages it (G2). To any other sender another author's announcement
     * does not exist: 404, as for an unknown id (L211.5, like L203.5).
     */
    private function manageable(Request $request, Announcement $announcement): void
    {
        abort_unless(Gate::forUser($request->user())->allows('manage', $announcement), 404);
    }

    /** One PDF, JPEG or PNG of at most 5 MB. */
    private const ATTACHMENT_RULES = ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'];

    /** @return array<string, mixed> the stored file's columns (private disk), or none */
    private function storedAttachment(Request $request): array
    {
        if (! $request->hasFile('attachment')) {
            return [];
        }
        $file = $request->file('attachment');

        return [
            'attachment_path' => $file->store('announcements', 'local'),
            'attachment_name' => mb_substr(basename((string) $file->getClientOriginalName()), 0, 255),
            'attachment_mime' => $file->getMimeType(),
            'attachment_size' => $file->getSize(),
        ];
    }

    /** @return array<string, mixed> an AdminAnnouncement (no raw audience, no stored path: G1) */
    private function present(Announcement $a, User $user): array
    {
        $manage = Gate::forUser($user)->allows('manage', $a);
        $status = $a->status();

        return [
            'id' => $a->id,
            'title' => $a->title,
            'body' => $a->body,
            'audience_kind' => $a->audience_kind,
            'status' => $status,
            'published_at' => $a->published_at?->toIso8601String(),
            'edited_at' => $a->edited_at?->toIso8601String(),
            'hidden_at' => $a->hidden_at?->toIso8601String(),
            'created_at' => $a->created_at?->toIso8601String(),
            'author' => $a->author ? ['id' => $a->author->id, 'name' => $a->author->name] : null,
            'attachment' => $a->attachmentDetails(),
            'reads_count' => (int) ($a->reads_count ?? $a->reads()->count()),
            'can' => [
                'edit' => $manage,
                'publish' => $manage && $status === 'draft',
                'hide' => $manage && $status !== 'hidden',
                'unhide' => $manage && $status === 'hidden',
                'delete' => $manage,
            ],
        ];
    }

    /** Resolve the audience into user rows and notify them (in-app + push); each row names the announcement. */
    private function deliver(Announcement $announcement): void
    {
        $users = AnnouncementAudience::users($announcement);
        NotificationService::notify($users, $announcement->conference_id, 'announcement',
            ['title' => $announcement->title, 'body' => $announcement->body],
            ['announcement_id' => $announcement->id]);
    }

    /** G5: an edit rewrites the title and body of every notification of it, withdrawn ones too; read marks stay. */
    private function rewriteNotifications(Announcement $announcement): void
    {
        $replace = ['title' => $announcement->title, 'body' => $announcement->body];
        AppNotification::withTrashed()->where('announcement_id', $announcement->id)->update([
            'title' => __('cuc.notifications.announcement.title', $replace),
            'body' => __('cuc.notifications.announcement.body', $replace),
        ]);
    }

    /**
     * Manual reminder for one form+period: notifies pastors of every district without a
     * submitted report — same recipient logic as the overdue sweep, deduped per day.
     */
    public function sendReminder(Request $request): JsonResponse
    {
        $input = $request->validate([
            'form_key' => ['required', 'string', 'exists:forms,key'],
            'period_id' => ['required', 'integer', 'exists:periods,id'],
        ]);
        $conference = $request->user()->conference;
        $form = Form::query()->where('key', $input['form_key'])->firstOrFail();
        $period = Period::findOrFail($input['period_id']);
        // L145: a retired form is chased no more for a period it is closed for.
        if (! $form->isOpenFor($period)) {
            throw AppException::invalid('form_retired', 'period_id');
        }

        // The structure listed on the period's start (L17).
        $on = $period->starts_on->toDateString();
        // The version governing the period decides who owes the report (D65, L118).
        $subjects = $form->subjectLevelFor($period) === 'zone'
            ? Zone::query()->whereIn('id', StructureTimeline::listedZoneIds($on))->get()->map(fn ($z) => ['type' => 'zone', 'id' => $z->id, 'name' => $z->name])
            : District::query()->whereIn('id', StructureTimeline::listedDistrictIds($on))->get()->map(fn ($d) => ['type' => 'district', 'id' => $d->id, 'name' => $d->name]);

        $sent = 0;
        foreach ($subjects as $subject) {
            $covered = Submission::query()->where('form_id', $form->id)->where('period_id', $period->id)
                ->where($subject['type'].'_id', $subject['id'])
                ->where('status', 'submitted')
                ->exists();
            if ($covered) {
                continue;
            }
            $key = "reminder:{$form->key}:{$period->id}:{$subject['type']}:{$subject['id']}:".ConferenceClock::today($form->conference_id);
            if (AppNotification::query()->where('type', 'report_reminder')->where('data->key', $key)->exists()) {
                continue;
            }
            $recipients = $subject['type'] === 'district'
                ? User::query()->where('status', 'approved')->whereHas('postings', fn ($q) => $q->activePastorate()->where('district_id', $subject['id']))->get()
                : User::query()->where('status', 'approved')->whereHas('postings', fn ($q) => $q->current()->where('post_type', Posting::TYPE_ZONE)->where('zone_id', $subject['id']))->get();
            NotificationService::notify($recipients, $conference->id, 'report_reminder',
                ['form' => $form->displayName(), 'subject' => $subject['name'], 'period' => $period->label, 'due' => $form->dueOn($period)->toDateString()],
                ['key' => $key, 'form' => $form->key, 'period_id' => $period->id]);
            $sent += $recipients->count();
        }
        AuditLogger::record('reminder.send', $conference->id, $request->user()->id, 'form', $form->id, [
            'period_id' => $period->id, 'recipients' => $sent,
        ]);

        return response()->json(['recipients' => $sent]);
    }
}
