<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AppNotification;
use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Announcements (publish → in-app notification + push to the resolved audience) and manual
 * reminders for unsubmitted reports (deduped once per day).
 */
class CommsAdminController extends Controller
{
    public function announcements(Request $request): JsonResponse
    {
        $rows = Announcement::query()->with('author:id,name')->withCount('reads')
            ->orderByDesc('created_at')->paginate(25);

        return response()->json($rows);
    }

    public function storeAnnouncement(Request $request): JsonResponse
    {
        $input = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
            'audience' => ['required', 'array'],
            'audience.roles' => ['nullable', 'array'],
            'audience.roles.*' => ['string', 'max:40'],
            'audience.zone_ids' => ['nullable', 'array'],
            'audience.zone_ids.*' => ['integer'],
            'audience.district_ids' => ['nullable', 'array'],
            'audience.district_ids.*' => ['integer'],
            'publish' => ['nullable', 'boolean'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);

        $path = $request->hasFile('attachment')
            ? $request->file('attachment')->store('announcements', 'local')
            : null;

        $announcement = Announcement::create([
            'conference_id' => $request->user()->conference_id,
            'author_id' => $request->user()->id,
            'title' => $input['title'],
            'body' => $input['body'],
            'audience' => $input['audience'],
            'attachment_path' => $path,
            'published_at' => ($input['publish'] ?? true) ? now() : null,
        ]);

        if ($announcement->published_at) {
            $this->deliver($announcement);
        }
        AuditLogger::record('announcement.create', $announcement->conference_id, $request->user()->id, 'announcement', $announcement->id, [
            'published' => (bool) $announcement->published_at,
        ]);

        return response()->json(['announcement' => $announcement->only('id', 'title', 'published_at')], 201);
    }

    public function publishAnnouncement(Request $request, Announcement $announcement): JsonResponse
    {
        abort_if($announcement->published_at !== null, 422, 'Already published.');
        $announcement->update(['published_at' => now()]);
        $this->deliver($announcement);
        AuditLogger::record('announcement.publish', $announcement->conference_id, $request->user()->id, 'announcement', $announcement->id);

        return response()->json(['announcement' => $announcement->only('id', 'title', 'published_at')]);
    }

    /** Resolve the audience spec into user rows and notify them (in-app + push). */
    private function deliver(Announcement $announcement): void
    {
        $audience = $announcement->audience ?? [];
        $users = $this->audienceUsers($announcement->conference_id, $audience);
        NotificationService::notify($users, $announcement->conference_id, 'announcement',
            ['title' => $announcement->title, 'body' => $announcement->body],
            ['announcement_id' => $announcement->id]);
    }

    /** @return Collection<int, User> */
    private function audienceUsers(int $conferenceId, array $audience): Collection
    {
        $base = User::query()->where('conference_id', $conferenceId)->where('status', 'approved');
        if (! empty($audience['roles'])) {
            return (clone $base)->whereHas('roles', fn ($q) => $q->whereIn('name', $audience['roles']))->get();
        }
        if (! empty($audience['district_ids'])) {
            return (clone $base)->whereHas('postings', fn ($q) => $q->where('status', 'active')->whereIn('district_id', $audience['district_ids']))->get();
        }
        if (! empty($audience['zone_ids'])) {
            $districtIds = District::query()->whereIn('zone_id', $audience['zone_ids'])->pluck('id');
            $posted = (clone $base)->whereHas('postings', fn ($q) => $q->where('status', 'active')->whereIn('district_id', $districtIds))->get();
            $leaders = (clone $base)->whereHas('zoneLeaderships', fn ($q) => $q->whereNull('ends_on')->whereIn('zone_id', $audience['zone_ids']))->get();

            return $posted->merge($leaders)->unique('id')->values();
        }

        return $base->get();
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

        $subjects = $form->subject_level === 'zone'
            ? \App\Models\Zone::query()->where('status', 'active')->get()->map(fn ($z) => ['type' => 'zone', 'id' => $z->id, 'name' => $z->name])
            : District::query()->where('status', 'active')->get()->map(fn ($d) => ['type' => 'district', 'id' => $d->id, 'name' => $d->name]);

        $sent = 0;
        foreach ($subjects as $subject) {
            $covered = Submission::query()->where('form_id', $form->id)->where('period_id', $period->id)
                ->where($subject['type'].'_id', $subject['id'])
                ->where('status', 'submitted')
                ->exists();
            if ($covered) {
                continue;
            }
            $key = "reminder:{$form->key}:{$period->id}:{$subject['type']}:{$subject['id']}:".now()->toDateString();
            if (AppNotification::query()->where('type', 'report_reminder')->where('data->key', $key)->exists()) {
                continue;
            }
            $recipients = $subject['type'] === 'district'
                ? User::query()->where('status', 'approved')->whereHas('postings', fn ($q) => $q->where('status', 'active')->where('district_id', $subject['id']))->get()
                : User::query()->where('status', 'approved')->whereHas('zoneLeaderships', fn ($q) => $q->whereNull('ends_on')->where('zone_id', $subject['id']))->get();
            NotificationService::notify($recipients, $conference->id, 'report_reminder',
                ['form' => $form->name, 'subject' => $subject['name'], 'period' => $period->label, 'due' => $form->dueOn($period)->toDateString()],
                ['key' => $key, 'form' => $form->key, 'period_id' => $period->id]);
            $sent += $recipients->count();
        }
        AuditLogger::record('reminder.send', $conference->id, $request->user()->id, 'form', $form->id, [
            'period_id' => $period->id, 'recipients' => $sent,
        ]);

        return response()->json(['recipients' => $sent]);
    }
}
