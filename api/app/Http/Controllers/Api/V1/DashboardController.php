<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $period = null;
        if ($request->filled('period')) {
            $period = \App\Models\Period::query()->find($request->integer('period'));
            abort_if(! $period || $period->cycle !== 'quarterly', 422, 'period must be a quarterly period');
        }
        $zone = $request->filled('zone') ? $request->integer('zone') : null;
        $scope = $request->query('scope');
        abort_unless($scope === null || in_array($scope, ['district', 'zone'], true), 422, 'scope must be district or zone');

        return response()->json(DashboardService::build($request->user(), $period, $zone, $scope));
    }
}
