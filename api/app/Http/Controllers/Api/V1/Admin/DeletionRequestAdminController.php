<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountDeletionRequest;
use App\Services\Accounts\AccountDeletions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * L254.2 (`users.manage`): the conference's requests to close an account. The IT admin closes or
 * refuses them; a privileged account's request is closed by a system owner at the console.
 */
class DeletionRequestAdminController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'status' => ['nullable', 'string', Rule::in(AccountDeletionRequest::STATUSES)],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = AccountDeletionRequest::query()->where('status', $input['status'] ?? AccountDeletionRequest::PENDING)
            ->with(['user.roles', 'decider:id,name'])->orderByDesc('id')->paginate(25);

        return response()->json([
            'data' => $page->getCollection()->map(fn (AccountDeletionRequest $r) => AccountDeletions::row($r))->values(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ],
        ]);
    }

    public function close(Request $request, AccountDeletionRequest $deletionRequest): JsonResponse
    {
        $input = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $note = trim((string) ($input['note'] ?? ''));
        AccountDeletions::close($deletionRequest, $request->user(), $note === '' ? null : $note);

        return response()->json(['ok' => true]);
    }

    public function refuse(Request $request, AccountDeletionRequest $deletionRequest): JsonResponse
    {
        $input = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']]);
        AccountDeletions::refuse($deletionRequest, $request->user(), trim($input['note']));

        return response()->json(['ok' => true]);
    }
}
