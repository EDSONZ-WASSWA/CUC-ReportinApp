<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\Giver;
use App\Models\GiverMergeProposal;
use App\Services\GivingAccess;
use App\Services\Treasury\GiverMerges;
use App\Services\Treasury\Givers;
use App\Services\Treasury\TreasuryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 11 (L303): a church's givers list, the notice, and merge proposals. Every read is limited
 * to the D2 roles and the church's auditors, and audited `givers.view` with ids and counts only.
 */
class GiverController extends Controller
{
    public function index(Request $request, Church $church): JsonResponse
    {
        $this->readable($request, $church);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'min:2', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'include_merged' => ['nullable', 'boolean'],
        ]);
        if (($data['q'] ?? null) !== null) {
            $found = Givers::search($church, (string) $data['q']);
            Givers::auditView($request->user(), $church, 'search', $found->count());

            return response()->json([
                'data' => $found->map(fn (Giver $g) => Givers::present($g))->values(),
                'meta' => ['page' => 1, 'per_page' => Givers::SUGGESTIONS, 'total' => $found->count()],
            ]);
        }
        $page = Givers::list($church, (bool) ($data['include_merged'] ?? false), (int) ($data['per_page'] ?? 50));
        Givers::auditView($request->user(), $church, 'list', count($page->items()));

        return response()->json([
            'data' => collect($page->items())->map(fn (Giver $g) => Givers::present($g))->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function similar(Request $request, Church $church): JsonResponse
    {
        // L315.5.1: part of adding a giver, so the church's treasurer and assistant only.
        abort_unless(TreasuryAccess::isTreasurerOf($request->user(), (int) $church->id), 403);
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120']]);
        $found = Givers::similar($church, (string) $data['name']);
        GivingAccess::shown();

        return response()->json(['data' => $found->map(fn (Giver $g) => Givers::present($g))->values()]);
    }

    public function notice(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('givers.view') || $user->can('givers.manage'), 403);
        $data = $request->validate(['locale' => ['nullable', 'string', 'regex:/^[a-z]{2}$/']]);

        return response()->json(Givers::notice((int) $user->conference_id, (string) ($data['locale'] ?? 'en')));
    }

    public function store(Request $request, Church $church): JsonResponse
    {
        abort_unless(TreasuryAccess::isTreasurerOf($request->user(), (int) $church->id), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'gender' => ['required', Rule::in(Giver::GENDERS)],
            'notice_version' => ['required', 'integer', 'min:1'],
            'informed' => ['required', 'boolean'],
            'similar_seen' => ['nullable', 'boolean'],
        ]);
        $data['informed'] = (bool) $data['informed'];
        $data['similar_seen'] = (bool) ($data['similar_seen'] ?? false);
        $giver = Givers::create($request->user(), $church, $data);
        GivingAccess::shown();

        return response()->json(['giver' => Givers::present($giver)], 201);
    }

    public function show(Request $request, Giver $giver): JsonResponse
    {
        $church = $this->churchOf($giver);
        $this->readable($request, $church);
        $giver->load(['adder:id,name', 'mergedInto:id,name']);
        $merges = GiverMergeProposal::query()->with(['keep', 'merge', 'proposer:id,name', 'decider:id,name'])
            ->where(fn ($q) => $q->where('keep_giver_id', $giver->id)->orWhere('merge_giver_id', $giver->id))
            ->latest('id')->limit(50)->get();
        Givers::auditView($request->user(), $church, 'giver', 1, (int) $giver->id);

        return response()->json([
            'giver' => Givers::present($giver),
            'merges' => $merges->map(fn (GiverMergeProposal $p) => GiverMerges::present($p))->values(),
        ]);
    }

    public function update(Request $request, Giver $giver): JsonResponse
    {
        $church = $this->churchOf($giver);
        abort_unless(TreasuryAccess::isTreasurerOf($request->user(), (int) $church->id), 403);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'gender' => ['sometimes', Rule::in(Giver::GENDERS)],
        ]);
        $giver = Givers::update($request->user(), $giver, $data);
        GivingAccess::shown();

        return response()->json(['giver' => Givers::present($giver)]);
    }

    public function propose(Request $request, Church $church): JsonResponse
    {
        abort_unless(TreasuryAccess::isTreasurerOf($request->user(), (int) $church->id), 403);
        $data = $request->validate([
            'keep_id' => ['required', 'integer'],
            'merge_id' => ['required', 'integer', 'different:keep_id'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $proposal = GiverMerges::propose($request->user(), $church, (int) $data['keep_id'], (int) $data['merge_id'], $data['note'] ?? null);
        GivingAccess::shown();

        return response()->json(['merge' => GiverMerges::present($proposal->load(['keep', 'merge', 'proposer:id,name']))], 201);
    }

    public function merges(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(GiverMergeProposal::STATUSES)],
            'church' => ['nullable', 'integer'],
        ]);
        $list = GiverMerges::visibleTo($request->user(), $data['status'] ?? null, isset($data['church']) ? (int) $data['church'] : null);
        // L315.5.1 (B18): proposals name givers, as the givers list: audited per church listed.
        foreach ($list->groupBy('church_id') as $proposals) {
            Givers::auditView($request->user(), $proposals->first()->church, 'merges', $proposals->count());
        }
        GivingAccess::shown();

        return response()->json(['data' => $list->map(fn (GiverMergeProposal $p) => GiverMerges::present($p))->values()]);
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $proposal = GiverMerges::confirm($request->user(), GiverMergeProposal::query()->findOrFail($id));
        GivingAccess::shown();

        return response()->json(['merge' => GiverMerges::present($proposal->load(['keep', 'merge', 'proposer:id,name', 'decider:id,name']))]);
    }

    public function refuse(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:2', 'max:500']]);
        $proposal = GiverMerges::refuse($request->user(), GiverMergeProposal::query()->findOrFail($id), (string) $data['note']);
        GivingAccess::shown();

        return response()->json(['merge' => GiverMerges::present($proposal->load(['keep', 'merge', 'proposer:id,name', 'decider:id,name']))]);
    }

    public function withdraw(Request $request, int $id): JsonResponse
    {
        $proposal = GiverMerges::withdraw($request->user(), GiverMergeProposal::query()->findOrFail($id));
        GivingAccess::shown();

        return response()->json(['merge' => GiverMerges::present($proposal->load(['keep', 'merge', 'proposer:id,name', 'decider:id,name']))]);
    }

    private function readable(Request $request, Church $church): void
    {
        if (! TreasuryAccess::readsGivers($request->user(), $church)) {
            throw AppException::forbidden();
        }
    }

    private function churchOf(Giver $giver): Church
    {
        return Church::query()->withTrashed()->findOrFail($giver->church_id);
    }
}
