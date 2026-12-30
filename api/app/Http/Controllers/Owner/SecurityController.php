<?php

namespace App\Http\Controllers\Owner;

use App\Models\SecurityFinding;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/** `/security` (L271.2): the findings of security:scan; an owner marks one reviewed with a note. */
final class SecurityController extends OwnerController
{
    public function index(Request $request): Response
    {
        $state = in_array($request->query('state'), ['open', 'reviewed'], true) ? (string) $request->query('state') : null;
        $rows = SecurityFinding::query()->with(['user:id,name', 'reviewer:id,name'])
            ->when($state === 'open', fn ($q) => $q->whereNull('reviewed_at'))
            ->when($state === 'reviewed', fn ($q) => $q->whereNotNull('reviewed_at'))
            ->orderByRaw('reviewed_at is null desc')->orderByDesc('found_at')->orderByDesc('id')
            ->limit(200)->get();

        return $this->page($request, 'security', ['state'], 'security', [
            'title' => __('owner.nav.security'),
            'rows' => $rows,
            'state' => $state,
        ]);
    }

    public function review(Request $request, int $finding): RedirectResponse|Response
    {
        $row = SecurityFinding::query()->findOrFail($finding);

        return $this->attempt(function () use ($request, $row) {
            $note = Validator::make($request->only('note'), ['note' => ['required', 'string', 'min:3', 'max:1000']])->validate()['note'];
            if ($row->reviewed_at === null) {
                $row->forceFill(['reviewed_at' => CarbonImmutable::now(), 'reviewed_by' => $this->owner()->id, 'review_note' => trim($note)])->save();
                AuditLogger::record('portal.finding_reviewed', $row->conference_id, $this->owner()->id, 'security_finding', $row->id,
                    ['finding_id' => $row->id, 'rule' => $row->rule]);
            }

            return redirect('/security')->with('status', __('owner.security.reviewed'));
        }, '/security');
    }
}
