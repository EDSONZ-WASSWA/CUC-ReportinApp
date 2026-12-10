<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Conference;
use App\Models\Zone;
use Illuminate\Http\JsonResponse;

class DirectoryController extends Controller
{
    /**
     * Zones and their districts for the public registration screen (public information, so no
     * sign-in and no conference scope). With several conferences the app asks for one first.
     */
    public function registration(): JsonResponse
    {
        $conferences = Conference::query()->where('status', 'active')->where('is_demo', false)->orderBy('name')->get();

        return response()->json(['conferences' => $conferences->map(fn (Conference $c) => [
            'id' => $c->id,
            'name' => $c->name,
            'zones' => Zone::withoutGlobalScope('conference')->where('conference_id', $c->id)
                ->with(['districts' => fn ($q) => $q->withoutGlobalScope('conference')->where('status', 'active')->orderBy('name')])
                ->orderBy('sort')->get()
                ->map(fn ($z) => [
                    'id' => $z->id, 'code' => $z->code, 'name' => $z->name, 'type' => $z->type,
                    'districts' => $z->districts->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values(),
                ]),
        ])]);
    }

    /**
     * Signed-in zones→districts directory for pickers (admin screens, churches, filters).
     * Conference-scoped by the model global scope.
     */
    public function org(): JsonResponse
    {
        return response()->json(['zones' => Zone::query()
            ->with(['districts' => fn ($q) => $q->orderBy('name')])
            ->orderBy('sort')->get()
            ->map(fn (Zone $z) => [
                'id' => $z->id, 'code' => $z->code, 'name' => $z->name, 'type' => $z->type,
                'districts' => $z->districts->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'status' => $d->status])->values(),
            ])]);
    }
}
