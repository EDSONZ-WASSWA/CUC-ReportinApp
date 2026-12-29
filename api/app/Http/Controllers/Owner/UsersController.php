<?php

namespace App\Http\Controllers\Owner;

use App\Models\DeviceSyncState;
use App\Models\RequestSample;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Support\Owner\PortalPlaces;
use App\Support\Phone;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/users` (L274.1): find an account by email, phone or id; its status, roles, postings (place
 * names), second step on or off, devices, sync health and last failed requests. Never a report or
 * a figure. Each account read is audited `portal.user_lookup {account_id}`.
 */
final class UsersController extends OwnerController
{
    public function index(Request $request): Response
    {
        $q = self::text($request, 'q', 191);
        $found = collect();
        $phone = $q === null || str_contains($q, '@') ? null : Phone::normalize($q);
        // Only an id, an email or a phone finds anyone; any other text finds no one (never "everyone").
        if ($q !== null && (ctype_digit($q) || str_contains($q, '@') || $phone)) {
            $found = User::withTrashed()
                ->where(function ($query) use ($q, $phone) {
                    if (ctype_digit($q)) {
                        $query->orWhere('id', (int) $q);
                    }
                    if (str_contains($q, '@')) {
                        $query->orWhere('email', mb_strtolower($q));
                    }
                    if ($phone) {
                        $query->orWhere('phone', $phone);
                    }
                })
                ->orderBy('id')->limit(20)->get(['id', 'name', 'email', 'conference_id', 'status', 'deleted_at']);
        }

        return $this->page($request, 'users', ['q'], 'users', [
            'title' => __('owner.nav.users'),
            'q' => $q,
            'found' => $found,
        ]);
    }

    public function show(Request $request, int $user): Response
    {
        $account = User::withTrashed()->with('conference:id,name')->findOrFail($user);
        AuditLogger::record('portal.user_lookup', $account->conference_id, $this->owner()->id, 'user', $account->id, ['account_id' => $account->id]);
        $postings = PortalPlaces::postings($account);
        $tokens = $account->tokens()->orderByDesc('last_used_at')->limit(50)->get();

        return $this->view('user', [
            'page' => 'users',
            'title' => $account->name,
            'account' => $account,
            'roles' => SecondStep::roleNames($account),
            'secondStep' => SecondStep::enabled($account),
            'postings' => $postings,
            'tokens' => $tokens,
            'sync' => DeviceSyncState::withoutGlobalScope('conference')->where('user_id', $account->id)->orderByDesc('reported_at')->limit(20)->get(),
            'failed' => RequestSample::query()->where('user_id', $account->id)->where('status', '>=', 400)->orderByDesc('id')->limit(20)->get(),
        ]);
    }
}
