<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Services\AnnouncementAudience;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** The announcements inbox every user sees: published announcements + read tracking. */
class AnnouncementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $readIds = AnnouncementRead::query()->where('user_id', $user->id)->pluck('announcement_id');
        // D40, G4: only announcements addressed to the caller, never hidden ones, all found in SQL
        // before the page is cut. Legacy rows (old JSON audiences, a closed set: none is written
        // from phase 7) are matched to the caller first.
        $kinds = AnnouncementAudience::kindsOf($user);
        $legacyIds = Announcement::query()->where('audience_kind', 'legacy')->whereNotNull('published_at')->whereNull('hidden_at')
            ->get(['id', 'author_id', 'audience_kind', 'audience'])
            ->filter(fn (Announcement $a) => AnnouncementAudience::isAddressedTo($user, $a, $kinds))->pluck('id');
        $rows = Announcement::query()->whereNotNull('published_at')->whereNull('hidden_at')->with('author:id,name')
            ->where(fn ($q) => $q->whereIn('audience_kind', $kinds)->orWhereIn('id', $legacyIds)->orWhere('author_id', $user->id))
            ->orderByDesc('published_at')->orderByDesc('id')->paginate(25);
        $rows->setCollection($rows->getCollection()->map(fn (Announcement $a) => [
            'id' => $a->id,
            'title' => $a->title,
            'body' => $a->body,
            'author' => $a->author?->name,
            'audience_kind' => $a->audience_kind,
            'published_at' => $a->published_at?->toIso8601String(),
            'read' => $readIds->contains($a->id),
            'has_attachment' => $a->attachment_path !== null,
            'attachment' => $a->attachmentDetails(),
            'edited_at' => $a->edited_at?->toIso8601String(),
        ]));

        return response()->json($rows);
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

    public function attachment(Request $request, Announcement $announcement)
    {
        abort_unless($this->visibleTo($request, $announcement), 404);
        abort_unless($announcement->attachment_path && Storage::disk('local')->exists($announcement->attachment_path), 404);

        return Storage::disk('local')->response($announcement->attachment_path, $announcement->attachment_name);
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
