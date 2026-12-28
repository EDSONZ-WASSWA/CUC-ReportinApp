<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AccountDeletionRequest;
use App\Services\Accounts\AccountDeletions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** L254.2: the person asks to close their own account, sees the request, and may withdraw it. */
class DeletionRequestController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $latest = AccountDeletionRequest::withoutGlobalScope('conference')->where('user_id', $request->user()->id)
            ->orderByDesc('id')->first();

        return response()->json(['deletion_request' => $latest ? AccountDeletions::mine($latest) : null]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'password' => ['required', 'string', 'max:200'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        $created = AccountDeletions::request($request->user(), $input['password'], trim($input['reason']));

        return response()->json(['deletion_request' => AccountDeletions::mine($created)], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        AccountDeletions::withdraw($request->user());

        return response()->json(['ok' => true]);
    }
}
