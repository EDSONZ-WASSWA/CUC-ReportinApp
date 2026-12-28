<?php

use App\Forms\Calculator;
use App\Forms\Definition;
use App\Models\Church;
use App\Models\District;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Setting;
use App\Models\Submission;
use App\Models\Translation;
use App\Models\User;
use App\Models\Zone;
use App\Services\ReportingRules;
use App\Services\SubmissionService;
use App\Services\Translations\Terms;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/*
 * Phase 6 dashboard (L168 to L171, L177): KPI ranges with the monthly tithe detail, the trend range,
 * the donut with "missing" only once past due and "not due yet" apart, by department, the zone and
 * station view per district, the extra statistics, and the figure sources' data migration.
 * The suite's date is 15 November 2026: the anchor month is November, its quarter Q4 2026, and the
 * year so far runs from 1 January to 30 November 2026.
 */

function p6dH(User $user): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();
    app()->forgetInstance(ReportingRules::class);
    app()->forgetInstance(Terms::class);

    return test()->tokenHeaders($user);
}

function p6dIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p6dQuarter(int $year, int $number): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', $year)->where('number', $number)->firstOrFail();
}

/** Every form live since before 2026, so each period of the year is owed. */
function p6dLiveAllYear(): void
{
    p6dIn(fn () => FormVersion::query()->whereNotNull('published_at')->update(['published_at' => '2025-12-01 08:00:00']));
}

function p6dChurch(District $district, string $name): Church
{
    return p6dIn(fn () => Church::query()->create(['district_id' => $district->id, 'name' => $name, 'type' => 'organised']));
}

/** A sent district report, its answers recalculated and its metrics flattened as a submit does. */
function p6dSend(string $formKey, Period $period, District $district, array $answers, bool $late = false): Submission
{
    return p6dIn(function () use ($formKey, $period, $district, $answers, $late) {
        $form = Form::query()->where('key', $formKey)->firstOrFail();
        $definition = new Definition($form->currentVersion->definition);
        $answers = Calculator::recalculate($definition, $answers);
        $submission = Submission::query()->create([
            'form_id' => $form->id, 'period_id' => $period->id, 'subject_type' => 'district', 'district_id' => $district->id,
            'form_version_id' => $form->current_version_id, 'zone_id' => $district->zone_id, 'status' => 'submitted',
            'is_late' => $late, 'submitted_at' => now(), 'reference_no' => 'P6D-'.$form->id.'-'.$period->id.'-'.$district->id, 'answers' => $answers,
        ]);
        SubmissionService::writeMetrics($submission, $definition, $answers);

        return $submission;
    });
}

/** One church row of the statistical report (the stats.6 formula: 3c + gains − losses). */
function p6dStats(Church $church, int $opening, array $moves): array
{
    return ['stats' => ['church_'.$church->id => ['_church_id' => $church->id, '3a' => 0, '3b' => 0, '3c' => $opening,
        '4a' => 0, '4b' => 0, '4c' => 0, '4d' => 0, '5a' => 0, '5b' => 0, '5c' => 0, '5d' => 0, '5e' => 0, '16a' => 0, '16b' => 0, ...$moves]],
        'decl' => ['declaration' => true]];
}

/** One church row of the tithe report: [received, remitted] per month, and the quarter's target. */
function p6dTithe(Church $church, array $months, int $target = 0): array
{
    $row = ['_church_id' => $church->id, 'quarterly_target' => $target, 'remarks' => 'p6'];
    foreach ($months as $i => [$received, $remitted]) {
        $row['m'.($i + 1).'_received'] = $received;
        $row['m'.($i + 1).'_remitted'] = $remitted;
    }

    return ['tithe' => ['church_'.$church->id => $row], 'decl' => ['declaration' => true]];
}

/** @return Collection<string, array<string, mixed>> the KPI cards by key */
function p6dKpis(array $dashboard): Collection
{
    return collect($dashboard['kpis'])->keyBy('key');
}

/** Makerere with one church that sent the statistics and tithe reports of Q3 and Q4 2026. */
function p6dMakerere(): array
{
    $district = test()->district('Makerere');
    $church = p6dChurch($district, 'Alpha Church');
    // Q3: 100 at the start, +5 baptisms +1 profession +2 letters, −1 letter −1 death → 106.
    p6dSend('secretary_stats_q', p6dQuarter(2026, 3), $district, p6dStats($church, 100, ['4a' => 5, '4b' => 1, '4c' => 2, '5a' => 1, '5b' => 1]));
    // Q4: 106 at the start, +8 +3 +2 +2, −2 −1 −1 −0 −1 → 116.
    p6dSend('secretary_stats_q', p6dQuarter(2026, 4), $district, p6dStats($church, 106,
        ['4a' => 8, '4b' => 3, '4c' => 2, '4d' => 2, '5a' => 2, '5b' => 1, '5c' => 1, '5e' => 1]));
    p6dSend('church_tithe_q', p6dQuarter(2026, 3), $district, p6dTithe($church, [[100000, 90000], [100000, 90000], [100000, 90000]], 400000));
    p6dSend('church_tithe_q', p6dQuarter(2026, 4), $district, p6dTithe($church, [[200000, 150000], [300000, 300000], [0, 0]]));

    return [$district, $church, test()->makeUser('district_pastor', $district)];
}

test('KPI cards follow their range: the year so far by default, the month from the monthly tithe detail (L169)', function () {
    [, , $pastor] = p6dMakerere();

    $res = $this->getJson('/api/v1/dashboard', p6dH($pastor))->assertOk();
    $kpis = p6dKpis($res->json());
    expect($kpis->keys()->all())->toBe(['membership', 'baptisms', 'tithe', 'reports_submitted'])
        ->and($res->json('context.range'))->toBe('ytd')
        ->and($res->json('context.month'))->toBe('2026-11')
        ->and($res->json('context.window'))->toBe(['from' => '2026-01-01', 'to' => '2026-11-30']);
    // Membership: the latest figure up to the end of the month's quarter; against the end of 2025.
    expect($kpis['membership'])->toMatchArray(['value' => 116.0, 'previous' => 0.0, 'range' => 'ytd', 'source_cycle' => 'quarterly',
        'from' => '2026-01-01', 'to' => '2026-11-30', 'as_of' => '2026-11-15', 'label' => 'Church membership', 'label_key' => 'dashboard.kpi_membership']);
    // Baptisms: Q3 and Q4 both start inside the year so far.
    expect($kpis['baptisms']['value'])->toEqual(13)
        // Tithe: Q1 to Q3 in full, then October and November of Q4 from the monthly columns.
        ->and($kpis['tithe']['value'])->toEqual(800000)
        ->and($kpis['tithe']['source_cycle'])->toBe('monthly')
        ->and($kpis['tithe']['unit'])->toBe('UGX')
        // Reports whose period ends inside the window: Q3's two (Q4 ends on 31 December).
        ->and($kpis['reports_submitted']['value'])->toBe(2)
        ->and($kpis['reports_submitted']['source_cycle'])->toBeNull();
    foreach ($kpis as $kpi) {
        expect($kpi['spark'])->toHaveCount(4); // the seeded quarters through Q4 2026
    }

    // One range per card: November's tithe is the second month of Q4, against October.
    $kpis = p6dKpis($this->getJson('/api/v1/dashboard?range_tithe=month&range_baptisms=quarter', p6dH($pastor))->assertOk()->json());
    expect($kpis['tithe'])->toMatchArray(['value' => 300000.0, 'previous' => 200000.0, 'range' => 'month', 'source_cycle' => 'monthly',
        'from' => '2026-11-01', 'to' => '2026-11-30'])
        ->and($kpis['baptisms'])->toMatchArray(['value' => 8.0, 'previous' => 5.0, 'range' => 'quarter'])
        ->and($kpis['membership']['range'])->toBe('ytd');

    // Another month: membership shows its quarter's figure (quarterly), tithe the month, against September.
    $kpis = p6dKpis($this->getJson('/api/v1/dashboard?range=month&month=2026-10', p6dH($pastor))->assertOk()->json());
    expect($kpis['membership'])->toMatchArray(['value' => 116.0, 'source_cycle' => 'quarterly', 'from' => '2026-10-01'])
        ->and($kpis['tithe'])->toMatchArray(['value' => 200000.0, 'previous' => 100000.0])
        ->and($kpis['reports_submitted']['value'])->toBe(0);

    // A month of Q3 makes Q3 the dashboard quarter; its quarter's reports are counted.
    $res = $this->getJson('/api/v1/dashboard?month=2026-09&range_reports_submitted=quarter', p6dH($pastor))->assertOk();
    expect($res->json('context.period.id'))->toBe(p6dQuarter(2026, 3)->id)
        ->and(p6dKpis($res->json())['reports_submitted'])->toMatchArray(['value' => 2, 'previous' => 0, 'from' => '2026-07-01', 'to' => '2026-09-30']);

    foreach (['month=2026-13', 'month=Nov', 'range=week', 'range_tithe=week', 'trend_range=12q', 'trend_range=year:26'] as $bad) {
        $this->getJson('/api/v1/dashboard?'.$bad, p6dH($pastor))->assertStatus(422);
    }
    // p8 L230.4: a card's range may be the fiscal year too.
    expect(p6dKpis($this->getJson('/api/v1/dashboard?range_tithe=year', p6dH($pastor))->assertOk()->json())['tithe']['range'])->toBe('year');
});

test('a card without its own range follows the dashboard range; with neither it is the year so far (L191)', function () {
    [, , $pastor] = p6dMakerere();

    $kpis = p6dKpis($this->getJson('/api/v1/dashboard', p6dH($pastor))->assertOk()->json());
    expect($kpis->pluck('range')->unique()->values()->all())->toBe(['ytd'])
        ->and($kpis->pluck('from')->unique()->values()->all())->toBe(['2026-01-01']);

    $kpis = p6dKpis($this->getJson('/api/v1/dashboard?range=quarter&range_tithe=month', p6dH($pastor))->assertOk()->json());
    foreach (['membership', 'baptisms', 'reports_submitted'] as $key) {
        expect($kpis[$key])->toMatchArray(['range' => 'quarter', 'from' => '2026-10-01', 'to' => '2026-12-31']);
    }
    expect($kpis['tithe'])->toMatchArray(['range' => 'month', 'from' => '2026-11-01', 'to' => '2026-11-30']);

    // Its own range alone: the other cards keep the year so far.
    $kpis = p6dKpis($this->getJson('/api/v1/dashboard?range_membership=month', p6dH($pastor))->assertOk()->json());
    expect($kpis['membership']['range'])->toBe('month')
        ->and($kpis->except('membership')->pluck('range')->unique()->values()->all())->toBe(['ytd']);
});

test('the trend draws the chosen quarters and names the years with figures (L170)', function () {
    [, , $pastor] = p6dMakerere();

    $res = $this->getJson('/api/v1/dashboard', p6dH($pastor))->assertOk();
    expect($res->json('context.trend_range'))->toBe('4q')
        ->and($res->json('context.trend_years'))->toBe([2026])
        ->and(collect($res->json('trend'))->pluck('label')->all())->toBe(['Q1 2026', 'Q2 2026', 'Q3 2026', 'Q4 2026'])
        ->and(collect($res->json('trend'))->pluck('membership')->all())->toEqual([0, 0, 106, 116])
        ->and(collect($res->json('trend'))->pluck('baptisms')->all())->toEqual([0, 0, 5, 8])
        ->and($res->json('trend.3'))->toHaveKeys(['period_id', 'label', 'year', 'number', 'membership', 'baptisms']);

    // Eight quarters: only 2026's are stored before Q4 2026. A year: that year's quarters.
    expect($this->getJson('/api/v1/dashboard?trend_range=8q', p6dH($pastor))->assertOk()->json('trend'))->toHaveCount(4)
        ->and(collect($this->getJson('/api/v1/dashboard?trend_range=year:2027', p6dH($pastor))->assertOk()->json('trend'))->pluck('label')->all())
        ->toBe(['Q1 2027', 'Q2 2027', 'Q3 2027', 'Q4 2027']);
});

test('extra statistics: membership growth, tithe per member by church, tithe sent on and target (L168)', function () {
    [$district, $church, $pastor] = p6dMakerere();

    $extra = $this->getJson('/api/v1/dashboard', p6dH($pastor))->assertOk()->json('extra');
    expect($extra)->toMatchArray(['range' => 'ytd', 'from' => '2026-01-01', 'to' => '2026-11-30', 'as_of' => '2026-11-15']);
    // Opening of the first quarter with a report (Q3: 100), closing of the last (Q4: 116).
    expect($extra['membership_growth'])->toMatchArray(['opening' => 100.0, 'closing' => 116.0, 'net' => 16.0, 'source_cycle' => 'quarterly'])
        ->and($extra['membership_growth']['gains'])->toEqual(['baptism' => 13.0, 'profession_of_faith' => 4.0, 'letters_in' => 4.0, 'adjustments' => 2.0, 'total' => 23.0])
        ->and($extra['membership_growth']['losses'])->toEqual(['letters_out' => 3.0, 'deaths' => 2.0, 'apostasy' => 1.0, 'missing' => 0.0, 'adjustments' => 1.0, 'total' => 7.0]);
    // The parts add up to the net.
    expect($extra['membership_growth']['gains']['total'] - $extra['membership_growth']['losses']['total'])->toBe($extra['membership_growth']['net']);

    // Per church, from church totals only (D2): the year's tithe ÷ the latest membership.
    $perMember = $extra['tithe_per_member'];
    $alpha = collect($perMember['by'])->firstWhere('id', $church->id);
    expect($perMember['level'])->toBe('church')
        ->and($perMember['unit'])->toBe('UGX')
        ->and($perMember['source_cycle'])->toBe('monthly')
        ->and($alpha)->toMatchArray(['name' => 'Alpha Church', 'tithe' => 800000.0, 'membership' => 116.0, 'per_member' => 6896.55])
        ->and($perMember['average'])->toBe(6896.55)
        ->and(collect($perMember['by'])->pluck('id')->all())->toBe(Church::withoutGlobalScope('conference')
        ->where('district_id', $district->id)->whereNull('retired_on')->orderBy('sort')->orderBy('name')->pluck('id')->all());

    // Remitted ÷ received over the year; received ÷ target where a target is set (Q3 only).
    expect($extra['tithe_ratios'])->toMatchArray(['received' => 800000.0, 'remitted' => 720000.0, 'remitted_pct' => 90.0,
        'target' => 400000.0, 'target_received' => 300000.0, 'target_pct' => 75.0]);
    // November alone: Q4 has no target.
    $ratios = $this->getJson('/api/v1/dashboard?range=month', p6dH($pastor))->assertOk()->json('extra.tithe_ratios');
    expect($ratios)->toMatchArray(['received' => 300000.0, 'remitted' => 300000.0, 'remitted_pct' => 100.0,
        'target' => null, 'target_received' => null, 'target_pct' => null]);
});

test('the donut counts missing only past due, not due yet apart, by department, over the range (L171)', function () {
    p6dLiveAllYear();
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    // Sabbath School: Q3 on time, Q2 late, Q1 never sent (past due), Q4 not due until January.
    p6dSend('sabbath_school_q', p6dQuarter(2026, 3), $district, []);
    p6dSend('sabbath_school_q', p6dQuarter(2026, 2), $district, [], late: true);

    $status = $this->getJson('/api/v1/dashboard', p6dH($pastor))->assertOk()->json('submission_status');
    expect($status)->toMatchArray(['range' => 'ytd', 'from' => '2026-01-01', 'to' => '2026-11-30'])
        ->and($status['expected'])->toBe($status['on_time'] + $status['late'] + $status['missing'] + $status['not_due'])
        ->and($status['by_zone'])->toBe([]);
    $byForm = collect($status['by_form'])->keyBy('form_key');
    expect($byForm['sabbath_school_q'])->toMatchArray(['expected' => 3, 'on_time' => 1, 'late' => 1, 'missing' => 1, 'not_due' => 0,
        'department' => ['key' => 'personal_ministry_amr_men', 'name' => $byForm['sabbath_school_q']['department']['name']]])
        // Monthly: January to November end inside the window; November is due in December.
        ->and($byForm['youth_m'])->toMatchArray(['expected' => 11, 'missing' => 10, 'not_due' => 1])
        ->and($byForm['secretary_stats_q']['department'])->toBeNull();

    // By department, the officers' forms last; each chip adds up its forms.
    $byDepartment = collect($status['by_department']);
    expect($byDepartment->last()['key'])->toBe('officers')
        ->and($byDepartment->last()['name'])->toBe('Officers')
        ->and($byDepartment->sum('expected'))->toBe($status['expected']);
    $pm = $byDepartment->firstWhere('key', 'personal_ministry_amr_men');
    $pmForms = collect($status['by_form'])->filter(fn ($f) => ($f['department']['key'] ?? null) === 'personal_ministry_amr_men');
    expect($pm['expected'])->toBe($pmForms->sum('expected'))
        ->and($pm['missing'])->toBe($pmForms->sum('missing'));

    // This quarter: Q4 is not due yet, so nothing is missing for it.
    $quarter = collect($this->getJson('/api/v1/dashboard?range=quarter', p6dH($pastor))->assertOk()->json('submission_status.by_form'))->keyBy('form_key');
    expect($quarter['sabbath_school_q'])->toMatchArray(['expected' => 1, 'on_time' => 0, 'missing' => 0, 'not_due' => 1]);

    // One meaning of open (L211.4, the L201 rule): a version with no applies_from has always applied,
    // however late it was published; a first version applying from a later day owes nothing before it.
    $youthVersions = fn () => FormVersion::query()->where('form_id', Form::query()->where('key', 'youth_m')->value('id'));
    p6dIn(fn () => $youthVersions()->update(['published_at' => '2026-10-10 08:00:00', 'applies_from' => null]));
    $youth = collect($this->getJson('/api/v1/dashboard', p6dH($pastor))->assertOk()->json('submission_status.by_form'))->firstWhere('form_key', 'youth_m');
    expect($youth)->toMatchArray(['expected' => 11, 'missing' => 10, 'not_due' => 1]);
    p6dIn(fn () => $youthVersions()->update(['applies_from' => '2026-10-01']));
    $youth = collect($this->getJson('/api/v1/dashboard', p6dH($pastor))->assertOk()->json('submission_status.by_form'))->firstWhere('form_key', 'youth_m');
    expect($youth)->toMatchArray(['expected' => 2, 'missing' => 1, 'not_due' => 1]);

    // Labels and department names in the caller's language when a translation is saved.
    p6dIn(function () {
        Translation::query()->create(['locale' => 'lg', 'namespace' => 'app', 'key' => 'dashboard.kpi_membership', 'value' => 'Abali mu kkanisa']);
        Translation::query()->create(['locale' => 'lg', 'namespace' => 'term', 'key' => 'department.personal_ministry_amr_men', 'value' => 'Obuweereza']);
    });
    $lg = $this->getJson('/api/v1/dashboard?locale=lg', p6dH($pastor))->assertOk();
    expect(p6dKpis($lg->json())['membership']['label'])->toBe('Abali mu kkanisa')
        ->and(p6dKpis($lg->json())['baptisms']['label'])->toBe('Baptisms')
        ->and(collect($lg->json('submission_status.by_department'))->firstWhere('key', 'personal_ministry_amr_men')['name'])->toBe('Obuweereza');
});

test('the conference donut keeps the quarter and splits missing from not due', function () {
    $officer = $this->makeUser('executive_secretary');
    $q3 = p6dQuarter(2026, 3);
    p6dSend('secretary_stats_q', $q3, $this->district('Makerere'), []);

    $q4 = $this->getJson('/api/v1/dashboard', p6dH($officer))->assertOk()->json('submission_status');
    expect($q4)->toMatchArray(['form_key' => 'secretary_stats_q', 'range' => 'quarter', 'from' => '2026-10-01', 'to' => '2026-12-31', 'missing' => 0])
        ->and($q4['not_due'])->toBe($q4['expected'] - $q4['on_time'] - $q4['late'])
        ->and(collect($q4['by_zone'])->sum('not_due'))->toBe($q4['not_due'])
        ->and(collect($q4['by_department'])->pluck('key')->all())->toBe(['officers']);

    $past = $this->getJson("/api/v1/dashboard?period={$q3->id}", p6dH($officer))->assertOk()->json('submission_status');
    expect($past['not_due'])->toBe(0)
        ->and($past['on_time'])->toBe(1)
        ->and($past['missing'])->toBe($past['expected'] - 1);
});

test('the zone view shows each district of the zone, and a station director gets the station view (L177)', function () {
    p6dLiveAllYear();
    [$makerere] = p6dMakerere();
    $wakiso = $this->district('Wakiso');
    p6dSend('secretary_stats_q', p6dQuarter(2026, 3), $wakiso, p6dStats(p6dChurch($wakiso, 'Beta Church'), 50, []), late: true);
    $zone = Zone::withoutGlobalScope('conference')->findOrFail($makerere->zone_id);
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $zone->id);

    $res = $this->getJson('/api/v1/dashboard', p6dH($leader))->assertOk();
    $inZone = District::withoutGlobalScope('conference')->where('zone_id', $zone->id)->whereNull('retired_on')->orderBy('name')->pluck('name')->all();
    expect($res->json('role_view'))->toBe('zone')
        ->and($res->json('context.zone'))->toBe(['id' => $zone->id, 'code' => $zone->code, 'name' => $zone->name, 'type' => 'zone'])
        ->and(collect($res->json('tithe_by_district'))->pluck('name')->all())->toBe($inZone)
        ->and(collect($res->json('membership_by_district'))->firstWhere('name', 'Makerere')['membership'])->toEqual(116)
        ->and(collect($res->json('tithe_by_district'))->firstWhere('name', 'Makerere'))->toMatchArray(['received' => 500000.0, 'remitted' => 450000.0])
        ->and($res->json('extra.tithe_per_member.level'))->toBe('district')
        ->and($res->json('submission_status.range'))->toBe('ytd');

    // Which forms each district has sent: the latest started period of each form ending in the window.
    $status = collect($res->json('district_status'))->keyBy('district.name');
    expect($status->keys()->all())->toBe($inZone);
    $stats = fn (string $name) => collect($status[$name]['forms'])->firstWhere('key', 'secretary_stats_q');
    expect($stats('Makerere'))->toMatchArray(['status' => 'on_time', 'period' => ['id' => p6dQuarter(2026, 3)->id, 'label' => 'Q3 2026', 'due_on' => '2026-10-05']])
        ->and($stats('Makerere')['submission_id'])->not->toBeNull()
        ->and($stats('Wakiso')['status'])->toBe('late')
        ->and($stats('Nansana'))->toMatchArray(['status' => 'missing', 'submission_id' => null])
        ->and(collect($status['Nansana']['forms'])->firstWhere('key', 'youth_m')['status'])->toBe('not_due')
        ->and($status['Makerere']['sent'] + $status['Makerere']['missing'] + $status['Makerere']['not_due'])->toBe(count($status['Makerere']['forms']));

    // The station director: the station view, labelled by type; its districts only.
    $station = Zone::withoutGlobalScope('conference')->where('code', 'SBS')->firstOrFail();
    $director = $this->makeUser('zone_leader');
    $this->postToZone($director, $station->id);
    $view = $this->getJson('/api/v1/dashboard', p6dH($director))->assertOk();
    expect($view->json('role_view'))->toBe('zone')
        ->and($view->json('context.zone.type'))->toBe('station')
        ->and(collect($view->json('district_status'))->pluck('district.name'))->toContain('Masaka')->not->toContain('Makerere');
});

test('the figure sources of phase 6 are added to a stored setting that lacks them, and removed again', function () {
    $migration = require database_path('migrations/2026_12_27_600001_add_phase6_dashboard_figures.php');
    $old = ['membership' => ['form_key' => 'secretary_stats_q', 'field_key' => 'stats.6'],
        'tithe_received' => ['form_key' => 'church_tithe_q', 'field_key' => 'tithe.total_received'],
        'statistics_report' => ['form_key' => 'secretary_stats_q']];
    $row = fn () => p6dIn(fn () => Setting::query()->where('key', 'dashboard.figures')->firstOrFail());
    p6dIn(fn () => $row()->update(['value' => $old]));

    $migration->up();
    $figures = $row()->fresh()->value;
    expect($figures['membership_opening'])->toBe(['form_key' => 'secretary_stats_q', 'field_key' => 'stats.3c'])
        ->and($figures['tithe_target'])->toBe(['form_key' => 'church_tithe_q', 'field_key' => 'tithe.quarterly_target'])
        ->and($figures['membership'])->toBe($old['membership'])
        ->and(count($figures))->toBe(3 + 16);
    // Every added source is valid for the settings screen's own checks.
    $admin = $this->makeUser('it_admin');
    $this->putJson('/api/v1/admin/settings', ['values' => ['dashboard.figures' => $figures]], p6dH($admin))->assertOk();

    $migration->down();
    expect($row()->fresh()->value)->toBe($old);

    // A conference that reads membership elsewhere gets no statistics keys.
    p6dIn(fn () => $row()->update(['value' => ['membership' => ['form_key' => 'sabbath_school_q', 'field_key' => 'a.a1']]]));
    $migration->up();
    expect($row()->fresh()->value)->toBe(['membership' => ['form_key' => 'sabbath_school_q', 'field_key' => 'a.a1']]);
});
