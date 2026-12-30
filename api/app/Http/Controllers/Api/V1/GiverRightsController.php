<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GiverRightsRequest;
use App\Services\Treasury\GiverRights;
use App\Services\Treasury\Givers;
use App\Services\Treasury\TreasuryDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Phase 11 (D47, L303.6, B1): a giver's access and correction requests. */
class GiverRightsController extends Controller
{
    private const STATUSES = ['open', 'done', 'refused'];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(GiverRightsRequest::TYPES)],
            'church_id' => ['required', 'integer'],
            'giver_name' => ['required', 'string', 'min:2', 'max:120'],
            'details' => ['nullable', 'string', 'max:2000'],
        ]);
        $logged = GiverRights::log($request->user(), $data);

        return response()->json(['request' => GiverRights::present($logged->load(['church', 'logger:id,name']), false)], 201);
    }

    public function logged(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(self::STATUSES)]]);
        $list = GiverRights::logged((int) $request->user()->conference_id, $data['status'] ?? null);

        return response()->json(['data' => $list->map(fn (GiverRightsRequest $r) => GiverRights::present($r, false))->values()]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(self::STATUSES)]]);
        $list = GiverRights::toCarryOut($request->user(), $data['status'] ?? null);

        return response()->json(['data' => $list->map(fn (GiverRightsRequest $r) => GiverRights::present($r, true))->values()]);
    }

    public function match(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['giver_id' => ['required', 'integer']]);
        $matched = GiverRights::match($request->user(), $this->find($id), (int) $data['giver_id']);

        return response()->json(['request' => GiverRights::present($matched->load(['church', 'logger:id,name', 'handler:id,name']), true)]);
    }

    public function export(Request $request, int $id, string $format): Response
    {
        $rights = $this->find($id);
        $doc = GiverRights::export($request->user(), $rights, $format);
        $name = 'giver-request-'.$rights->id.'.'.$format;

        return $format === 'pdf' ? TreasuryDocument::pdf($doc, $name) : TreasuryDocument::xlsx($doc, $name);
    }

    public function correct(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'gender' => ['sometimes', Rule::in(['M', 'F'])],
        ]);
        $giver = GiverRights::correct($request->user(), $this->find($id), $data);

        return response()->json(['giver' => Givers::present($giver)]);
    }

    public function close(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['done', 'refused'])],
            'note' => ['required', 'string', 'min:2', 'max:1000'],
        ]);
        $closed = GiverRights::close($request->user(), $this->find($id), (string) $data['outcome'], (string) $data['note']);

        return response()->json(['request' => GiverRights::present($closed->load(['church', 'logger:id,name', 'handler:id,name']), true)]);
    }

    private function find(int $id): GiverRightsRequest
    {
        return GiverRightsRequest::query()->with('church')->findOrFail($id);
    }
}
