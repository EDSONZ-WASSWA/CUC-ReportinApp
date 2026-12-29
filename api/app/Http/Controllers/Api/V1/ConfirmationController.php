<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Accounts\Confirmations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * L265.2: the officer named in a seat or a delegation the IT admin prepared confirms or declines
 * it. Only that officer sees it (`404` for anyone else); until confirmed it grants nothing.
 */
class ConfirmationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => Confirmations::waitingFor($request->user())]);
    }

    public function confirmSeat(Request $request, int $id): JsonResponse
    {
        return response()->json(['confirmation' => Confirmations::confirmSeat($id, $request->user())]);
    }

    public function declineSeat(Request $request, int $id): JsonResponse
    {
        return response()->json(['confirmation' => Confirmations::declineSeat($id, $request->user())]);
    }

    public function confirmDelegation(Request $request, int $id): JsonResponse
    {
        return response()->json(['confirmation' => Confirmations::confirmDelegation($id, $request->user())]);
    }

    public function declineDelegation(Request $request, int $id): JsonResponse
    {
        return response()->json(['confirmation' => Confirmations::declineDelegation($id, $request->user())]);
    }
}
