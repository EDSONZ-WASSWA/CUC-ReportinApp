<?php

namespace App\Http\Controllers\Owner;

use App\Models\Conference;
use App\Services\AuditLogger;
use App\Services\Treasury\Retention;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/retention` (L340.4, D47): each conference's retention of givers' names as the IT admin set it,
 * and whether a system owner has confirmed it. Confirming and withdrawing are each behind a confirm
 * page (L340.6), as the portal's account, job and maintenance changes are. The change goes through
 * the service of `POST /admin/privacy/retention-confirmed`: its rules and its audit
 * (`privacy.retention.confirm`), marked `via: portal`. No name and no giving figure on any page.
 */
final class RetentionController extends OwnerController
{
    public const ACTIONS = ['confirm', 'withdraw'];

    public function index(Request $request): Response
    {
        return $this->page($request, 'retention', [], 'retention', [
            'title' => __('owner.nav.retention'),
            'conferences' => Retention::states(),
        ]);
    }

    /** The confirm page (L340.6): the conference, what a run removes and from which year, and the POST form. */
    public function confirm(Request $request): Response
    {
        $action = $request->query('action');
        $id = self::number($request, 'conference_id');
        abort_unless(in_array($action, self::ACTIONS, true) && $id !== null, 404);
        $conference = Conference::query()->findOrFail($id);

        // Audited as the other confirm pages are: the page and the change, never free text (L283.8).
        return $this->page($request, 'retention', [], 'retention-confirm', [
            'title' => __("owner.retention.{$action}_title"),
            'action' => $action,
            'conference' => Retention::state($conference),
        ], ['confirm' => $action, 'conference_id' => (int) $conference->id]);
    }

    public function save(Request $request): RedirectResponse|Response
    {
        return $this->attempt(function () use ($request) {
            $done = AuditLogger::within(['via' => 'portal'], fn () => Retention::confirm(
                $this->owner(), $request->only(array_keys(Retention::CONFIRM_RULES)), (array) __('owner.retention.attributes'),
            ));

            return redirect('/retention')->with('status', __($done['confirmed'] ? 'owner.retention.done_confirmed' : 'owner.retention.done_withdrawn'));
        }, self::back($request));
    }

    /** A refusal goes back to the confirm page it came from, or to the list when the form named no conference. */
    private static function back(Request $request): string
    {
        $id = $request->input('conference_id');
        if (! is_scalar($id) || preg_match('/^\d{1,18}$/', (string) $id) !== 1) {
            return '/retention';
        }
        $action = in_array($request->input('confirmed'), [0, '0', false, 'false'], true) ? 'withdraw' : 'confirm';

        return '/retention/confirm?'.http_build_query(['conference_id' => (int) $id, 'action' => $action]);
    }
}
