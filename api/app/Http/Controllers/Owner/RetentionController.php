<?php

namespace App\Http\Controllers\Owner;

use App\Services\AuditLogger;
use App\Services\Treasury\Retention;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/retention` (L340.4, D47): each conference's retention of givers' names as the IT admin set it,
 * and whether a system owner has confirmed it. An owner confirms, or withdraws the confirmation,
 * through the service of `POST /admin/privacy/retention-confirmed`: its rules and its audit
 * (`privacy.retention.confirm`), marked `via: portal`. No name and no giving figure on the page.
 */
final class RetentionController extends OwnerController
{
    public function index(Request $request): Response
    {
        return $this->page($request, 'retention', [], 'retention', [
            'title' => __('owner.nav.retention'),
            'conferences' => Retention::states(),
        ]);
    }

    public function confirm(Request $request): RedirectResponse|Response
    {
        return $this->attempt(function () use ($request) {
            $done = AuditLogger::within(['via' => 'portal'], fn () => Retention::confirm(
                $this->owner(), $request->only(array_keys(Retention::CONFIRM_RULES)), (array) __('owner.retention.attributes'),
            ));

            return redirect('/retention')->with('status', __($done['confirmed'] ? 'owner.retention.done_confirmed' : 'owner.retention.done_withdrawn'));
        }, '/retention');
    }
}
