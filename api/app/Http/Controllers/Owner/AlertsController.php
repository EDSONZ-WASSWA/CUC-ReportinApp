<?php

namespace App\Http\Controllers\Owner;

use App\Models\OwnerAlertSent;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `/alerts` (L276.6): the alerts sent, newest first, with who received them; never the email. */
final class AlertsController extends OwnerController
{
    public function __invoke(Request $request): Response
    {
        return $this->page($request, 'alerts', [], 'alerts', [
            'title' => __('owner.nav.alerts'),
            'rows' => OwnerAlertSent::query()->orderByDesc('sent_at')->orderByDesc('id')->limit(200)->get(),
        ]);
    }
}
