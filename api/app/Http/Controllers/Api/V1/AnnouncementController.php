<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\User;
use App\Services\AnnouncementAudience;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/** The announcements inbox every user sees: published announcements + read tracking. */
class AnnouncementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $rows = self::inbox($user)->with('author:id,name')->orderByDesc('published_at')->orderByDesc('id')->paginate(25);
        // The read marks of this page's rows only.
        $ids = $rows->getCollection()->pluck('id');
        $read = $ids->isEmpty() ? [] : AnnouncementRead::query()->where('user_id', $user->id)->whereIn('announcement_id', $ids)
            ->pluck('announcement_id')->flip()->all();
        $rows->setCollection($rows->getCollection()->map(fn (Announcement $a) => self::item($a, isset($read[$a->id]))));

        return response()->json($rows);
    }

    /**
     * One announcement (L203.5), in the inbox item's shape: for its audience while it is published
     * and not hidden (the inbox's own query), for its author and moderators in any state. Anyone
     * else gets 404, so a hidden announcement is not confirmed to exist. Reading it marks nothing
     * read (POST …/read does) and is not audited. L212.4: `state` (draft, published, hidden) is the
     * real one for the author and moderators; the audience only ever reads a published one.
     */
    public function show(Request $request, Announcement $announcement): JsonResponse
    {
        $user = $request->user();
        $anyState = Gate::forUser($user)->allows('viewInAnyState', $announcement);
        abort_unless($anyState || self::inbox($user)->whereKey($announcement->id)->exists(), 404);
        $announcement->loadMissing('author:id,name');
        $read = AnnouncementRead::query()->where('user_id', $user->id)->where('announcement_id', $announcement->id)->exists();

        return response()->json([...self::item($announcement, $read), 'state' => $anyState ? $announcement->status() : 'published']);
    }

    public function read(Request $request, Announcement $announcement): JsonResponse
    {
        abort_unless($this->visibleTo($request, $announcement), 404);
        AnnouncementRead::query()->firstOrCreate([
            'conference_id' => $request->user()->conference_id,
            'announcement_id' => $announcement->id,
            'user_id' => $request->user()->id,
        ]);

        return response()->json(['ok' => true]);
    }

    /** The file: for its audience as the inbox reads it, for its author and moderators in any state (L211.8). */
    public function attachment(Request $request, Announcement $announcement)
    {
        abort_unless(Gate::forUser($request->user())->allows('viewInAnyState', $announcement) || $this->visibleTo($request, $announcement), 404);
        abort_unless($announcement->attachment_path && Storage::disk('local')->exists($announcement->attachment_path), 404);

        return Storage::disk('local')->response($announcement->attachment_path, $announcement->attachment_name);
    }

    /**
     * D40, G4: the caller's inbox, found in SQL: published, not hidden, addressed to the caller (or
     * written by them). Legacy rows (old JSON audiences, a closed set: none is written from phase 7)
     * are matched to the caller first.
     */
    private static function inbox(User $user): Builder
    {
        $kinds = AnnouncementAudience::kindsOf($user);
        $legacyIds = Announcement::query()->where('audience_kind', 'legacy')->whereNotNull('published_at')->whereNull('hidden_at')
            ->get(['id', 'author_id', 'audience_kind', 'audience'])
            ->filter(fn (Announcement $a) => AnnouncementAudience::isAddressedTo($user, $a, $kinds))->pluck('id');

        return Announcement::query()->whereNotNull('published_at')->whereNull('hidden_at')
            ->where(fn ($q) => $q->whereIn('audience_kind', $kinds)->orWhereIn('id', $legacyIds)->orWhere('author_id', $user->id));
    }

    /** @return array<string, mixed> one inbox item */
    private static function item(Announcement $a, bool $read): array
    {
        return [
            'id' => $a->id,
            'title' => $a->title,
            'body' => $a->body,
            'author' => $a->author?->name,
            'audience_kind' => $a->audience_kind,
            'published_at' => $a->published_at?->toIso8601String(),
            'read' => $read,
            'has_attachment' => $a->attachment_path !== null,
            'attachment' => $a->attachmentDetails(),
            'edited_at' => $a->edited_at?->toIso8601String(),
        ];
    }

    /** Published (or the caller's own draft), not hidden, and addressed to the caller — the inbox rule. */
    private function visibleTo(Request $request, Announcement $announcement): bool
    {
        $user = $request->user();

        return $announcement->hidden_at === null
            && ($announcement->published_at !== null || $announcement->author_id === $user->id)
            && AnnouncementAudience::isAddressedTo($user, $announcement);
    }
}
