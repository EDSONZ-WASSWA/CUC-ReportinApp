<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Approver side of registration. Routes require the users.approve permission. */
class RegistrationController extends Controller
{
    public function __construct(private readonly ApprovalService $approvals) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->approvals->pending($request->user())]);
    }

    public function approve(Request $request, int $user): JsonResponse
    {
        $this->approvals->approve($request->user(), $user);

        return response()->json(['ok' => true]);
    }

    public function reject(Request $request, int $user): JsonResponse
    {
        // L246.7: the person is told why, so a reason is required.
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->approvals->reject($request->user(), $user, trim($input['reason']));

        return response()->json(['ok' => true]);
    }
}
