<?php

use App\Models\Backup;
use App\Models\Church;
use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/*
 * Phase 6 scope fixes (docs/p6/DESIGN.md section 2): a pastor reaches no other district on any
 * district or church route (F1, the quarter tab's leak; F3, the churches list), and the blocks a
 * pastor must meet are tested (F4). Pinned to a day before 2027 (TestCase::onDate).
 */
beforeEach(fn () => $this->onDate(TestCase::BEFORE_2027));

function p6sH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p6sIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p6sChurch(District $district, string $name): Church
{
    return p6sIn(fn () => Church::query()->create(['district_id' => $district->id, 'name' => $name, 'type' => 'organised']));
}

function p6sQuarter(): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')
        ->where('starts_on', '<=', now()->toDateString())->orderByDesc('year')->orderByDesc('number')->firstOrFail();
}

/** A sent report of another district, so its id can be tried. */
function p6sOtherReport(District $district): Submission
{
    return p6sIn(function () use ($district) {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();

        return Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => p6sQuarter()->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => 'submitted', 'answers' => [], 'submitted_at' => now(), 'reference_no' => 'P6S-'.$district->id,
        ]);
    });
}

test('F1: a pastor reaches no other district on any district or church route', function () {
    $own = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $own);
    $sameZone = $this->district('Wakiso');
    $otherZone = $this->district('Masaka');
    $q = p6sQuarter();
    $month = now()->format('Y-m');
    $h = fn () => p6sH($pastor);

    foreach ([$sameZone, $otherZone] as $other) {
        $church = p6sChurch($other, "P6 Scope Church {$other->id}");
        $report = p6sOtherReport($other);

        // The leak the gap map found: the quarter tab of another district (F1).
        $this->getJson("/api/v1/districts/{$other->id}/quarter?year={$q->year}&quarter={$q->number}", $h())->assertForbidden();
        $this->getJson("/api/v1/districts/{$other->id}/overview?month={$month}", $h())->assertForbidden();
        $this->getJson("/api/v1/districts/{$other->id}/church-grid?month={$month}", $h())->assertForbidden();
        $this->postJson("/api/v1/districts/{$other->id}/church-grid/submit", ['month' => $month, 'declaration' => true], $h())->assertForbidden();
        $this->getJson("/api/v1/districts/{$other->id}/churches/{$church->id}/monthly?month={$month}", $h())->assertForbidden();
        $this->patchJson("/api/v1/districts/{$other->id}/churches/{$church->id}/monthly", ['month' => $month, 'values' => ['memberships' => 1]], $h())->assertForbidden();
        $this->putJson("/api/v1/districts/{$other->id}", ['name' => 'Renamed'], $h())->assertForbidden();
        $this->putJson("/api/v1/churches/{$church->id}", ['name' => 'Renamed'], $h())->assertForbidden();
        $this->postJson('/api/v1/churches', ['district_id' => $other->id, 'name' => 'Planted', 'type' => 'organised'], $h())->assertForbidden();
        $this->getJson("/api/v1/reports/church-figures?district_id={$other->id}&period_id={$q->id}", $h())->assertForbidden();
        $this->getJson("/api/v1/submissions/{$report->id}", $h())->assertForbidden();
        $this->getJson("/api/v1/submissions/{$report->id}/paper", $h())->assertForbidden();
        // L191: another district on the list filter is refused (as F3), not answered with an empty list.
        $this->getJson("/api/v1/submissions?district={$other->id}", $h())->assertForbidden();
        // A church of another district under the pastor's own district id is not found.
        $this->getJson("/api/v1/districts/{$own->id}/churches/{$church->id}/monthly?month={$month}", $h())->assertNotFound();
    }

    // The pastor's own district still answers.
    $tab = $this->getJson("/api/v1/districts/{$own->id}/quarter?year={$q->year}&quarter={$q->number}", $h())->assertOk();
    expect($tab->json('forms'))->not->toBeEmpty()
        ->and($tab->json())->not->toHaveKey('visible');
});

test('F1: the quarter tab follows the roster: a zone leader sees the zone\'s districts only, an officer every district', function () {
    $inZone = $this->district('Wakiso');
    $outside = $this->district('Masaka');
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $inZone->zone_id);
    $officer = $this->makeUser('executive_secretary');
    $q = p6sQuarter();
    $uri = fn (District $d) => "/api/v1/districts/{$d->id}/quarter?year={$q->year}&quarter={$q->number}";

    expect($this->getJson($uri($inZone), p6sH($leader))->assertOk()->json('forms'))->not->toBeEmpty();
    $this->getJson($uri($outside), p6sH($leader))->assertForbidden();
    $this->getJson($uri($outside), p6sH($officer))->assertOk();

    // A departmental director sees the district only through the forms their unit sees.
    $director = $this->makeUser('departmental_director');
    $this->postToUnit($director, 'personal_ministry_amr_men');
    $keys = collect($this->getJson($uri($outside), p6sH($director))->assertOk()->json('forms'))->pluck('form.key');
    expect($keys)->toContain('sabbath_school_q')->not->toContain('youth_q');
});

test('F3: the churches list takes another district only for those who see every district', function () {
    $own = $this->district('Makerere');
    $other = $this->district('Masaka');
    p6sChurch($other, 'P6 F3 Church');
    $pastor = $this->makeUser('district_pastor', $own);
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $other->zone_id);
    $officer = $this->makeUser('president');

    $this->getJson("/api/v1/churches?district={$other->id}", p6sH($pastor))->assertForbidden();
    $this->getJson("/api/v1/churches?district={$own->id}", p6sH($pastor))->assertOk();
    // Without the filter the pastor's own list, unchanged.
    $names = collect($this->getJson('/api/v1/churches', p6sH($pastor))->assertOk()->json('data'))->pluck('name');
    expect($names)->not->toContain('P6 F3 Church');
    // The station director leads the station: its districts' churches are his to list.
    expect(collect($this->getJson("/api/v1/churches?district={$other->id}", p6sH($leader))->assertOk()->json('data'))->pluck('name'))
        ->toContain('P6 F3 Church');
    $this->getJson("/api/v1/churches?district={$own->id}", p6sH($leader))->assertForbidden();
    $this->getJson("/api/v1/churches?district={$other->id}", p6sH($officer))->assertOk();
});

test('F4: a pastor cannot run or download a backup, nor approve any registration but a treasurer of the district', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $backup = Backup::query()->create(['conference_id' => $this->cuc()->id, 'path' => 'backups/p6.sql.gz', 'size' => 10]);

    $this->postJson('/api/v1/backups', [], p6sH($pastor))->assertForbidden();
    $this->get("/api/v1/backups/{$backup->id}/download", p6sH($pastor))->assertForbidden();
    expect(Backup::query()->count())->toBe(1);

    // A pending pastor registration: the IT admin's to decide (D19, D37, L178).
    $pending = User::factory()->create(['conference_id' => $this->cuc()->id, 'status' => 'pending']);
    p6sIn(fn () => Posting::query()->create([
        'user_id' => $pending->id, 'post_type' => 'district', 'district_id' => $district->id,
        'position' => 'associate_pastor', 'status' => 'pending', 'starts_on' => now()->toDateString(),
    ]));
    $this->postJson("/api/v1/registrations/{$pending->id}/approve", [], p6sH($pastor))->assertForbidden();
    $this->postJson("/api/v1/registrations/{$pending->id}/reject", ['reason' => 'No'], p6sH($pastor))->assertForbidden();
    $this->postJson("/api/v1/treasurer-registrations/{$pending->id}/approve", [], p6sH($pastor))->assertNotFound();
    $this->postJson("/api/v1/treasurer-registrations/{$pending->id}/reject", [], p6sH($pastor))->assertNotFound();

    // A treasurer of another district's church is not theirs either.
    $otherChurch = p6sChurch($this->district('Masaka'), 'P6 F4 Church');
    $treasurer = User::factory()->create(['conference_id' => $this->cuc()->id, 'status' => 'pending']);
    p6sIn(fn () => Posting::query()->create([
        'user_id' => $treasurer->id, 'post_type' => 'church', 'district_id' => $otherChurch->district_id, 'church_id' => $otherChurch->id,
        'position' => 'church_treasurer', 'status' => 'pending', 'starts_on' => now()->toDateString(),
    ]));
    $this->postJson("/api/v1/treasurer-registrations/{$treasurer->id}/approve", [], p6sH($pastor))->assertForbidden();
    expect($pending->fresh()->status)->toBe('pending')->and($treasurer->fresh()->status)->toBe('pending');
});

test('F2: the profile counts a late-sent report as sent and the district\'s sends this year, whoever sent them', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $associate = $this->makeUser('associate_pastor', $district, 'associate_pastor');
    $tile = fn (User $u, string $key) => collect($this->getJson('/api/v1/me/summary', p6sH($u))->assertOk()->json('tiles'))
        ->firstWhere('key', $key)['value'] ?? null;
    $due = $tile($pastor, 'reports_due');
    expect($tile($pastor, 'submitted_ytd'))->toBe(0);

    // The associate sends this quarter's Sabbath School report, after its due date.
    p6sIn(function () use ($district, $associate) {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();
        Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => p6sQuarter()->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => 'submitted', 'is_late' => true, 'answers' => [], 'submitted_by' => $associate->id,
            'submitted_at' => now(), 'reference_no' => 'P6S-F2',
        ]);
    });

    expect($tile($pastor, 'reports_due'))->toBe($due - 1)
        ->and($tile($pastor, 'submitted_ytd'))->toBe(1)
        ->and($tile($associate, 'submitted_ytd'))->toBe(1);
    // Another district's pastor counts nothing of it.
    expect($tile($this->makeUser('district_pastor', $this->district('Wakiso')), 'submitted_ytd'))->toBe(0);
});

test('/me tells a zone from the station on every zone it names (D38, L177)', function () {
    $station = Zone::withoutGlobalScope('conference')->where('code', 'SBS')->firstOrFail();
    $zone = Zone::withoutGlobalScope('conference')->where('code', 'CKZ')->firstOrFail();
    $director = $this->makeUser('zone_leader');
    $this->postToZone($director, $station->id);
    $leader = $this->makeUser('zone_leader', $this->district('Makerere'));
    $this->postToZone($leader, $zone->id);

    $me = $this->getJson('/api/v1/me', p6sH($director))->assertOk();
    expect($me->json('user.zone_leaderships'))->toBe([['zone' => ['id' => $station->id, 'code' => 'SBS', 'name' => $station->name, 'type' => 'station'], 'type' => 'station']])
        ->and(collect($me->json('user.all_postings'))->firstWhere('post_type', 'zone')['zone']['type'])->toBe('station');

    $me = $this->getJson('/api/v1/me', p6sH($leader))->assertOk();
    expect($me->json('user.zone_leaderships.0.type'))->toBe('zone')
        ->and($me->json('user.postings.0.zone.type'))->toBe('zone');
});
