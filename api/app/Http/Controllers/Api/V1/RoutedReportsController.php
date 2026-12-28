<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Reports\RoutedCards;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET reports/routed (L224): My Reports' cards, one per form each of the caller's offices receives. */
class RoutedReportsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(RoutedCards::build($request->user()));
    }
}
