<?php

use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Support\CurrentConference;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/*
 * L177 (D38): filling as a zone takes effect only through a zone of type `zone`; a station director
 * fills nothing. L185: each My Forms item names its subject, so the app lists zone-level reports
 * only in the zone view. The suite runs on 15 November 2026: the Women's Ministries Q4 2026 report
 * is still a zone report (D65, L118).
 */

function p6fH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p6fQuarter(int $year, int $number): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', $year)->where('number', $number)->firstOrFail();
}

/** @return Collection<int, array<string, mixed>> */
function p6fMyForms(User $user): Collection
{
    return collect(test()->getJson('/api/v1/my/forms', p6fH($user))->assertOk()->json('data'));
}

test('a station director fills no zone-level form, a zone leader of a zone does (L177)', function () {
    $station = Zone::withoutGlobalScope('conference')->where('code', 'SBS')->firstOrFail();
    $zone = Zone::withoutGlobalScope('conference')->findOrFail($this->district('Makerere')->zone_id);
    expect($station->type)->toBe('station')->and($zone->type)->toBe('zone');
    $director = $this->makeUser('zone_leader');
    $this->postToZone($director, $station->id);
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $zone->id);
    $q4 = p6fQuarter(2026, 4);

    // My Forms: the zone leader lists the Women's zone quarter as a zone report; the station director
    // lists no zone-level report at all.
    $women = p6fMyForms($leader)->first(fn (array $i) => $i['form']['key'] === 'womens_ministries_q' && $i['period']['id'] === $q4->id);
    expect($women)->not->toBeNull()
        ->and($women['subject'])->toBe(['type' => 'zone', 'id' => $zone->id]);
    $directorForms = p6fMyForms($director);
    expect($directorForms->where('subject.type', 'zone')->all())->toBe([])
        ->and($directorForms->pluck('form.key')->all())->not->toContain('womens_ministries_q');

    // Starting the report: refused for the station director, a zone report for the zone leader.
    $this->postJson("/api/v1/forms/womens_ministries_q/periods/{$q4->id}/draft", [], p6fH($director))->assertForbidden();
    $draft = $this->postJson("/api/v1/forms/womens_ministries_q/periods/{$q4->id}/draft", [], p6fH($leader))->assertSuccessful();
    expect($draft->json('submission.subject.type'))->toBe('zone')
        ->and($draft->json('submission.zone_id'))->toBe($zone->id);

    // A station's zone report made before L177: its director may neither save nor send it.
    $old = app(CurrentConference::class)->within($this->cuc()->id, function () use ($station, $q4) {
        $form = Form::query()->where('key', 'womens_ministries_q')->firstOrFail();

        return Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => $q4->id,
            'subject_type' => 'zone', 'zone_id' => $station->id, 'status' => 'draft', 'answers' => [],
        ]);
    });
    $this->putJson("/api/v1/submissions/{$old->id}", ['answers' => ['report' => ['retreats' => 1]]], p6fH($director))->assertForbidden();
    $this->postJson("/api/v1/submissions/{$old->id}/submit", [], p6fH($director))->assertForbidden();
});

test('My Forms names the subject of each report: district for a pastor (L185)', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);

    $items = p6fMyForms($pastor);
    expect($items)->not->toBeEmpty()
        ->and($items->pluck('subject.type')->unique()->values()->all())->toBe(['district'])
        ->and($items->pluck('subject.id')->unique()->values()->all())->toBe([$district->id]);
});
