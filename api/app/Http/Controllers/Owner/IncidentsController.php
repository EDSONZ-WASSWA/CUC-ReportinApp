<?php

namespace App\Http\Controllers\Owner;

use App\Models\Incident;
use App\Models\IncidentStep;
use App\Services\AuditLogger;
use App\Services\OwnerAlerts;
use App\Support\ConferenceClock;
use App\Support\Settings\Registry;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/incidents` (L271.3, D47): the breach checklist. An incident records when it was found, the
 * categories affected (never the data itself) and who handled it; each step of
 * `privacy.breach_steps` gets a tick, a date and a note. Incidents are never deleted.
 */
final class IncidentsController extends OwnerController
{
    public function index(Request $request): Response
    {
        return $this->page($request, 'incidents', [], 'incidents', [
            'title' => __('owner.nav.incidents'),
            'rows' => Incident::query()->with(['steps', 'handler:id,name'])->orderByDesc('found_at')->orderByDesc('id')->limit(200)->get(),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->page($request, 'incidents', [], 'incident-new', [
            'title' => __('owner.incidents.new'),
            'categories' => Incident::CATEGORIES,
            'owners' => OwnerAlerts::systemOwners(),
            'steps' => self::steps(),
            'timezone' => ConferenceClock::timezone(),
        ]);
    }

    public function store(Request $request): RedirectResponse|Response
    {
        return $this->attempt(function () use ($request) {
            $owners = OwnerAlerts::systemOwners()->pluck('id')->all();
            // The form's time is the conference's local time, as on every portal page.
            $timezone = ConferenceClock::timezone();
            $input = Validator::make($request->only(['found_at', 'categories', 'summary', 'handled_by']), [
                'found_at' => ['required', 'date_format:Y-m-d\TH:i',
                    'before_or_equal:'.CarbonImmutable::now($timezone)->addMinutes(5)->format('Y-m-d\TH:i')],
                'categories' => ['required', 'array', 'min:1'],
                'categories.*' => ['string', Rule::in(Incident::CATEGORIES)],
                'summary' => ['required', 'string', 'min:3', 'max:500'],
                'handled_by' => ['nullable', 'integer', Rule::in($owners)],
            ])->validate();
            $owner = $this->owner();
            $incident = DB::transaction(function () use ($input, $owner, $timezone) {
                $incident = Incident::query()->create([
                    'found_at' => CarbonImmutable::parse($input['found_at'], $timezone)->utc(),
                    'categories' => array_values(array_unique($input['categories'])),
                    'summary' => trim($input['summary']),
                    'handled_by' => $input['handled_by'] ?? null,
                    'status' => Incident::OPEN,
                    'created_by' => $owner->id,
                ]);
                foreach (self::steps() as $i => $label) {
                    IncidentStep::query()->create(['incident_id' => $incident->id, 'position' => $i + 1, 'label' => $label]);
                }
                AuditLogger::record('portal.incident_created', null, $owner->id, 'incident', $incident->id,
                    ['incident_id' => $incident->id, 'categories' => $incident->categories]);

                return $incident;
            });

            return redirect('/incidents/'.$incident->id)->with('status', __('owner.incidents.created'));
        }, '/incidents/new');
    }

    public function show(Request $request, int $incident): Response
    {
        $row = Incident::query()->with(['steps.doer:id,name', 'handler:id,name', 'creator:id,name', 'closer:id,name'])->findOrFail($incident);

        return $this->page($request, 'incidents', [], 'incident', [
            'title' => __('owner.incidents.title', ['id' => $row->id]),
            'incident' => $row,
        ]);
    }

    public function step(Request $request, int $incident, int $step): RedirectResponse|Response
    {
        $row = Incident::query()->findOrFail($incident);
        $stepRow = IncidentStep::query()->where('incident_id', $row->id)->where('position', $step)->firstOrFail();

        return $this->attempt(function () use ($request, $row, $stepRow) {
            if ($row->status !== Incident::OPEN) {
                return redirect('/incidents/'.$row->id)->withErrors(['action' => __('owner.incidents.closed_already')]);
            }
            $input = Validator::make($request->only(['done_on', 'note']), [
                'done_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::now()->addDay()->toDateString()],
                'note' => ['nullable', 'string', 'max:1000'],
            ])->validate();
            $stepRow->forceFill(['done_on' => $input['done_on'], 'note' => isset($input['note']) ? trim($input['note']) : null, 'done_by' => $this->owner()->id])->save();
            AuditLogger::record('portal.incident_step', null, $this->owner()->id, 'incident', $row->id,
                ['incident_id' => $row->id, 'step' => $stepRow->position]);

            return redirect('/incidents/'.$row->id)->with('status', __('owner.incidents.step_saved'));
        }, '/incidents/'.$row->id);
    }

    public function close(Request $request, int $incident): RedirectResponse
    {
        $row = Incident::query()->findOrFail($incident);
        if ($row->status === Incident::OPEN) {
            $row->forceFill(['status' => Incident::CLOSED, 'closed_at' => CarbonImmutable::now(), 'closed_by' => $this->owner()->id])->save();
            AuditLogger::record('portal.incident_closed', null, $this->owner()->id, 'incident', $row->id, ['incident_id' => $row->id]);
        }

        return redirect('/incidents/'.$row->id)->with('status', __('owner.incidents.closed'));
    }

    /** @return list<string> */
    private static function steps(): array
    {
        $steps = Settings::instance()->system('privacy.breach_steps');

        return is_array($steps) && $steps !== [] ? array_values(array_map('strval', $steps)) : Registry::BREACH_STEPS;
    }
}
