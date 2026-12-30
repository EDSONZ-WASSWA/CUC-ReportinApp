<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\ChurchLocalFund;
use App\Services\Treasury\LocalFunds;
use App\Services\Treasury\TreasuryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 11 (L304.2, P49): a church's own local funds. */
class LocalFundController extends Controller
{
    public function index(Request $request, Church $church): JsonResponse
    {
        $user = $request->user();
        abort_unless(TreasuryAccess::isTreasurerOf($user, (int) $church->id) || TreasuryAccess::isPastorOf($user, $church)
            || TreasuryAccess::readsGiving($user, $church) || $user->can('treasury.workspace'), 403);

        return response()->json([
            'data' => LocalFunds::of($church)->map(fn (ChurchLocalFund $f) => LocalFunds::present($f))->values(),
            'max' => LocalFunds::max((int) $church->conference_id),
        ]);
    }

    public function store(Request $request, Church $church): JsonResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'min:2', 'max:60']]);

        return response()->json(['local_fund' => LocalFunds::present(LocalFunds::propose($request->user(), $church, (string) $data['label']))], 201);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $fund = LocalFunds::decide($request->user(), ChurchLocalFund::query()->findOrFail($id), true, null);

        return response()->json(['local_fund' => LocalFunds::present($fund->load(['proposer:id,name', 'approver:id,name']))]);
    }

    public function refuse(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:2', 'max:500']]);
        $fund = LocalFunds::decide($request->user(), ChurchLocalFund::query()->findOrFail($id), false, (string) $data['note']);

        return response()->json(['local_fund' => LocalFunds::present($fund->load(['proposer:id,name', 'approver:id,name']))]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'min:2', 'max:60']]);
        $fund = LocalFunds::rename($request->user(), ChurchLocalFund::query()->findOrFail($id), (string) $data['label']);

        return response()->json(['local_fund' => LocalFunds::present($fund->load(['proposer:id,name', 'approver:id,name']))]);
    }

    public function retire(Request $request, int $id): JsonResponse
    {
        $fund = LocalFunds::retire($request->user(), ChurchLocalFund::query()->findOrFail($id));

        return response()->json(['local_fund' => LocalFunds::present($fund->load(['proposer:id,name', 'approver:id,name']))]);
    }
}
