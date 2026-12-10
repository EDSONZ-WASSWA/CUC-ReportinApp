<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** The announcements inbox every user sees: published announcements + read tracking. */
class AnnouncementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $readIds = AnnouncementRead::query()->where('user_id', $request->user()->id)->pluck('announcement_id');
        $rows = Announcement::query()->whereNotNull('published_at')->with('author:id,name')
            ->orderByDesc('published_at')->paginate(25);
        $rows->setCollection($rows->getCollection()->map(fn (Announcement $a) => [
            'id' => $a->id,
            'title' => $a->title,
            'body' => $a->body,
            'author' => $a->author?->name,
            'published_at' => $a->published_at?->toIso8601String(),
            'read' => $readIds->contains($a->id),
            'has_attachment' => $a->attachment_path !== null,
        ]));

        return response()->json($rows);
    }

    public function read(Request $request, Announcement $announcement): JsonResponse
    {
        AnnouncementRead::query()->firstOrCreate([
            'conference_id' => $request->user()->conference_id,
            'announcement_id' => $announcement->id,
            'user_id' => $request->user()->id,
        ]);

        return response()->json(['ok' => true]);
    }

    public function attachment(Request $request, Announcement $announcement)
    {
        abort_unless($announcement->attachment_path && Storage::disk('local')->exists($announcement->attachment_path), 404);

        return Storage::disk('local')->response($announcement->attachment_path);
    }
}
