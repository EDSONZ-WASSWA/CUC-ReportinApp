<?php

use App\Forms\Calculator;
use App\Forms\Definition;
use App\Models\Church;
use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\PeriodWaiver;
use App\Models\Setting;
use App\Models\Submission;
use App\Models\User;
use App\Services\ReportingRules;
use App\Services\Structure\StructureTimeline;
use App\Services\SubmissionService;
use App\Services\Translations\Terms;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/*
 * Phase 8 officer Home (L222, L223, L230, G5): the place (zone › district › church) and one fiscal
 * window (year, quarter, month) redraw every card and chart; the bars follow the place level; one
 * church's figures come from its own rows, "not available" when a figure has none; the tithe card
 * shows progress against the quarterly target; the conference view drops the districts list;
 * waived subjects are counted apart; unknown ids answer 404 and ids that disagree 422.
 * The suite's date is 15 November 2026 and CUC's fiscal year starts in January.
 */

function p8hH(User $user): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();
    StructureTimeline::forget();
    app()->forgetInstance(ReportingRules::class);
    app()->forgetInstance(Terms::class);

    return test()->tokenHeaders($user);
}

function p8hIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p8hQuarter(int $year, int $number): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', $year)->where('number', $number)->firstOrFail();
}

function p8hChurch(District $district, string $name): Church
{
    return p8hIn(fn () => Church::query()->create(['district_id' => $district->id, 'name' => $name, 'type' => 'organised']));
}

/** A sent district report, recalculated and flattened into metrics as a submit does. */
function p8hSend(string $formKey, Period $period, District $district, array $answers): Submission
{
    return p8hIn(function () use ($formKey, $period, $district, $answers) {
        $form = Form::query()->where('key', $formKey)->firstOrFail();
        $definition = new Definition($form->currentVersion->definition);
        $answers = Calculator::recalculate($definition, $answers);
        $submission = Submission::query()->create([
            'form_id' => $form->id, 'period_id' => $period->id, 'subject_type' => 'district', 'district_id' => $district->id,
            'form_version_id' => $form->current_version_id, 'zone_id' => $district->zone_id, 'status' => 'submitted',
            'is_late' => false, 'submitted_at' => now(), 'reference_no' => 'P8H-'.$form->id.'-'.$period->id.'-'.$district->id, 'answers' => $answers,
        ]);
        SubmissionService::writeMetrics($submission, $definition, $answers);

        return $submission;
    });
}

/** Church rows of the statistical report: [church, opening membership, baptisms]. */
function p8hStats(array $rows): array
{
    $out = [];
    foreach ($rows as [$church, $opening, $baptisms]) {
        $out['church_'.$church->id] = ['_church_id' => $church->id, '3a' => 0, '3b' => 0, '3c' => $opening, '4a' => $baptisms,
            '4b' => 0, '4c' => 0, '4d' => 0, '5a' => 0, '5b' => 0, '5c' => 0, '5d' => 0, '5e' => 0, '16a' => 0, '16b' => 0];
    }

    return ['stats' => $out, 'decl' => ['declaration' => true]];
}

/** Church rows of the tithe report: [church, [[received, remitted] per month], quarterly target]. */
function p8hTithe(array $rows): array
{
    $out = [];
    foreach ($rows as [$church, $months, $target]) {
        $row = ['_church_id' => $church->id, 'quarterly_target' => $target, 'remarks' => 'p8'];
        foreach ($months as $i => [$received, $remitted]) {
            $row['m'.($i + 1).'_received'] = $received;
            $row['m'.($i + 1).'_remitted'] = $remitted;
        }
        $out['church_'.$church->id] = $row;
    }

    return ['tithe' => $out, 'decl' => ['declaration' => true]];
}

/**
 * Makerere with two churches and Masaka with one, each sending the statistics and tithe reports of
 * Q3 and Q4 2026. Alpha: 106 then 116 members (5 then 8 baptisms), tithe 300,000 in Q3 against a
 * target of 400,000 and 200,000 + 300,000 in Q4. Beta: 50 then 52 (1 then 2). Masaka's Gamma: 70.
 *
 * @return array{0: District, 1: Church, 2: Church, 3: District}
 */
function p8hWorld(): array
{
    $makerere = test()->district('Makerere');
    $masaka = test()->district('Masaka');
    $alpha = p8hChurch($makerere, 'Alpha Church');
    $beta = p8hChurch($makerere, 'Beta Church');
    $gamma = p8hChurch($masaka, 'Gamma Church');
    p8hSend('secretary_stats_q', p8hQuarter(2026, 3), $makerere, p8hStats([[$alpha, 101, 5], [$beta, 49, 1]]));
    p8hSend('secretary_stats_q', p8hQuarter(2026, 4), $makerere, p8hStats([[$alpha, 108, 8], [$beta, 50, 2]]));
    p8hSend('secretary_stats_q', p8hQuarter(2026, 4), $masaka, p8hStats([[$gamma, 70, 0]]));
    p8hSend('church_tithe_q', p8hQuarter(2026, 3), $makerere, p8hTithe([
        [$alpha, [[100000, 90000], [100000, 90000], [100000, 90000]], 400000],
        [$beta, [[10000, 10000], [10000, 10000], [10000, 10000]], 0],
    ]));
    p8hSend('church_tithe_q', p8hQuarter(2026, 4), $makerere, p8hTithe([
        [$alpha, [[200000, 150000], [300000, 300000], [0, 0]], 0],
        [$beta, [[20000, 20000], [0, 0], [0, 0]], 0],
    ]));
    p8hSend('church_tithe_q', p8hQuarter(2026, 4), $masaka, p8hTithe([[$gamma, [[5000, 5000], [5000, 5000], [0, 0]], 0]]));

    return [$makerere, $alpha, $beta, $masaka];
}

/** @return Collection<string, array<string, mixed>> */
function p8hKpis(array $home): Collection
{
    return collect($home['kpis'])->keyBy('key');
}

test('the officer Home defaults to the fiscal year so far, names its years and quarters, and drops the districts list (L222.2, L230.4, L223.5)', function () {
    /** @var TestCase $this */
    [$makerere] = p8hWorld();
    $president = $this->makeUser('president');

    $home = $this->getJson('/api/v1/dashboard?range=year', p8hH($president))->assertOk()->json();
    $kpis = p8hKpis($home);
    expect($home['role_view'])->toBe('conference')
        ->and($home['context'])->toMatchArray(['level' => 'conference', 'district' => null, 'church' => null, 'zone' => null,
            'year' => 2026, 'range' => 'year', 'window' => ['from' => '2026-01-01', 'to' => '2026-11-30']])
        ->and($home['context']['years'])->toBe([['year' => 2026, 'label' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']])
        ->and(collect($home['context']['quarters'])->pluck('label')->all())->toBe(['Q1 2026', 'Q2 2026', 'Q3 2026', 'Q4 2026'])
        ->and($home['context']['quarters'][3])->toMatchArray(['id' => p8hQuarter(2026, 4)->id, 'starts_on' => '2026-10-01', 'ends_on' => '2026-12-31'])
        ->and($home)->not->toHaveKey('districts');
    // Membership: 116 + 52 + 70 at the end of Q4; baptisms 5 + 1 + 8 + 2; tithe Q3 in full, then October and November.
    expect($kpis['membership'])->toMatchArray(['value' => 238.0, 'range' => 'year', 'from' => '2026-01-01', 'to' => '2026-11-30',
        'place' => ['type' => 'conference', 'id' => null, 'name' => null], 'available' => true])
        ->and($kpis['baptisms']['value'])->toEqual(16)
        ->and($kpis['tithe']['value'])->toEqual(300000 + 30000 + 500000 + 20000 + 10000)
        // The target: Q3's 400,000 for Alpha's district against Makerere's Q3 tithe (Alpha's and Beta's rows).
        ->and($kpis['tithe']['target'])->toEqual(['amount' => 400000.0, 'received' => 330000.0, 'pct' => 82.5])
        ->and($kpis['reports_submitted']['place'])->toBe(['type' => 'conference', 'id' => null, 'name' => null]);
    // Bars by zone over the window, not the dashboard quarter.
    $zone = collect($home['tithe_by_zone'])->firstWhere('zone_id', $makerere->zone_id);
    expect($zone['received'])->toEqual(850000)
        ->and($home)->not->toHaveKey('tithe_by_district')->not->toHaveKey('tithe_by_church');

    // Another fiscal year counts whole; one not started has no quarters yet.
    $later = $this->getJson('/api/v1/dashboard?range=year&year=2027', p8hH($president))->assertOk()->json();
    expect($later['context'])->toMatchArray(['year' => 2027, 'window' => ['from' => '2027-01-01', 'to' => '2027-12-31'], 'quarters' => []])
        ->and(p8hKpis($later)['tithe']['value'])->toEqual(0)
        ->and(p8hKpis($later)['tithe']['target'])->toBeNull();
});

test('a quarter and a month window redraw the cards, the target and the bars (L222.2, L222.3, L223.4)', function () {
    /** @var TestCase $this */
    [$makerere] = p8hWorld();
    $president = $this->makeUser('president');

    $q3 = $this->getJson('/api/v1/dashboard?range=quarter&period='.p8hQuarter(2026, 3)->id, p8hH($president))->assertOk()->json();
    expect(p8hKpis($q3)['tithe']['value'])->toEqual(330000)
        ->and(p8hKpis($q3)['tithe']['target'])->toEqual(['amount' => 400000.0, 'received' => 330000.0, 'pct' => 82.5])
        ->and(p8hKpis($q3)['membership']['value'])->toEqual(156)
        ->and(collect($q3['tithe_by_zone'])->firstWhere('zone_id', $makerere->zone_id)['received'])->toEqual(330000)
        ->and(collect($q3['membership_by_zone'])->firstWhere('zone_id', $makerere->zone_id)['membership'])->toEqual(156);

    // October: the month's column of Q4; membership is the quarterly figure of the month's quarter.
    $october = $this->getJson('/api/v1/dashboard?range=month&month=2026-10', p8hH($president))->assertOk()->json();
    expect(p8hKpis($october)['tithe'])->toMatchArray(['value' => 225000.0, 'source_cycle' => 'monthly', 'target' => null])
        ->and(p8hKpis($october)['membership']['value'])->toEqual(238)
        ->and(collect($october['tithe_by_zone'])->firstWhere('zone_id', $makerere->zone_id)['received'])->toEqual(220000);
});

test('a zone shows bars by district, a district bars by church, each over the window (L223.2)', function () {
    /** @var TestCase $this */
    [$makerere, $alpha, $beta] = p8hWorld();
    $president = $this->makeUser('president');

    $zone = $this->getJson("/api/v1/dashboard?range=year&zone={$makerere->zone_id}", p8hH($president))->assertOk()->json();
    expect($zone['context']['level'])->toBe('zone')
        ->and($zone['context']['zone']['id'])->toBe($makerere->zone_id)
        ->and(p8hKpis($zone)['membership']['place'])->toMatchArray(['type' => 'zone', 'id' => $makerere->zone_id])
        ->and(collect($zone['tithe_by_district'])->firstWhere('district_id', $makerere->id))->toMatchArray(['name' => 'Makerere', 'received' => 850000.0])
        ->and(collect($zone['membership_by_district'])->firstWhere('district_id', $makerere->id)['membership'])->toEqual(168)
        ->and($zone)->not->toHaveKey('tithe_by_zone')->not->toHaveKey('districts');

    $district = $this->getJson("/api/v1/dashboard?range=year&district={$makerere->id}", p8hH($president))->assertOk()->json();
    expect($district['context'])->toMatchArray(['level' => 'district', 'district' => ['id' => $makerere->id, 'name' => 'Makerere'], 'church' => null])
        ->and($district['context']['zone']['id'])->toBe($makerere->zone_id)
        ->and(p8hKpis($district)['membership'])->toMatchArray(['value' => 168.0, 'place' => ['type' => 'district', 'id' => $makerere->id, 'name' => 'Makerere']])
        ->and(p8hKpis($district)['tithe']['value'])->toEqual(850000)
        ->and($district['tithe_by_church'])->toEqual([
            ['church_id' => $alpha->id, 'name' => 'Alpha Church', 'received' => 800000.0, 'remitted' => 720000.0],
            ['church_id' => $beta->id, 'name' => 'Beta Church', 'received' => 50000.0, 'remitted' => 50000.0],
        ])
        ->and(collect($district['membership_by_church'])->pluck('membership', 'church_id')->all())->toEqual([$alpha->id => 116, $beta->id => 52])
        // The donut counts the one district.
        ->and($district['submission_status']['expected'])->toBe(1)
        ->and($district)->not->toHaveKey('tithe_by_zone')->not->toHaveKey('tithe_by_district');
});

test('one church: its own rows, the district\'s reports count, its own trend and no bars (L223.2, L223.3)', function () {
    /** @var TestCase $this */
    [$makerere, $alpha] = p8hWorld();
    $president = $this->makeUser('president');

    $home = $this->getJson("/api/v1/dashboard?range=year&church={$alpha->id}", p8hH($president))->assertOk()->json();
    $kpis = p8hKpis($home);
    expect($home['context'])->toMatchArray(['level' => 'church', 'church' => ['id' => $alpha->id, 'name' => 'Alpha Church'],
        'district' => ['id' => $makerere->id, 'name' => 'Makerere']])
        ->and($home['context']['zone']['id'])->toBe($makerere->zone_id)
        ->and($kpis['membership'])->toMatchArray(['value' => 116.0, 'available' => true, 'place' => ['type' => 'church', 'id' => $alpha->id, 'name' => 'Alpha Church']])
        ->and($kpis['baptisms']['value'])->toEqual(13)
        ->and($kpis['tithe']['value'])->toEqual(800000)
        ->and($kpis['tithe']['target'])->toEqual(['amount' => 400000.0, 'received' => 300000.0, 'pct' => 75.0])
        // Reports belong to the district: its four reports of Q3 and Q4 (Q4's end is after the window, so Q3's two).
        ->and($kpis['reports_submitted']['place'])->toBe(['type' => 'district', 'id' => $makerere->id, 'name' => 'Makerere'])
        ->and($kpis['reports_submitted']['value'])->toEqual(2)
        ->and(collect($home['trend'])->pluck('membership', 'label')->only(['Q3 2026', 'Q4 2026'])->all())->toEqual(['Q3 2026' => 106, 'Q4 2026' => 116])
        ->and(collect($home['membership_trend'])->pluck('value')->all())->toEqual([106, 116]);
    foreach (['tithe_by_zone', 'tithe_by_district', 'tithe_by_church', 'membership_by_zone', 'membership_by_district', 'membership_by_church'] as $key) {
        expect($home)->not->toHaveKey($key);
    }
});

test('a figure with no church rows is not available for one church, never the district total (L223.3)', function () {
    /** @var TestCase $this */
    [, $alpha] = p8hWorld();
    $president = $this->makeUser('president');
    // Baptisms read from a field outside the church table: no church rows.
    p8hIn(function () {
        $row = Setting::query()->where('key', 'dashboard.figures')->firstOrFail();
        $row->update(['value' => [...$row->value, 'baptisms' => ['form_key' => 'secretary_stats_q', 'field_key' => 'decl.declaration']]]);
    });

    $home = $this->getJson("/api/v1/dashboard?range=year&church={$alpha->id}", p8hH($president))->assertOk()->json();
    expect(p8hKpis($home)['baptisms'])->toMatchArray(['value' => null, 'previous' => null, 'spark' => [], 'available' => false])
        ->and(p8hKpis($home)['membership']['available'])->toBeTrue()
        ->and(collect($home['trend'])->pluck('baptisms')->unique()->all())->toBe([null]);
});

test('waived districts are counted apart on the donut and the period summaries (L230.1)', function () {
    /** @var TestCase $this */
    [, , , $masaka] = p8hWorld();
    $president = $this->makeUser('president');
    $before = $this->getJson('/api/v1/dashboard?range=year', p8hH($president))->assertOk()->json('submission_status');
    $kyanja = $this->district('Kyanja');
    p8hIn(fn () => PeriodWaiver::query()->create([
        'form_id' => Form::query()->where('key', 'secretary_stats_q')->value('id'), 'period_id' => p8hQuarter(2026, 4)->id,
        'subject_type' => 'district', 'district_id' => $kyanja->id, 'reason' => 'Merged this quarter',
        'granted_by' => $president->id, 'granted_at' => now(),
    ]));
    // A waiver on a district that sent its report changes nothing.
    p8hIn(fn () => PeriodWaiver::query()->create([
        'form_id' => Form::query()->where('key', 'secretary_stats_q')->value('id'), 'period_id' => p8hQuarter(2026, 4)->id,
        'subject_type' => 'district', 'district_id' => $masaka->id, 'reason' => 'Sent anyway',
        'granted_by' => $president->id, 'granted_at' => now(),
    ]));

    $home = $this->getJson('/api/v1/dashboard?range=year', p8hH($president))->assertOk()->json();
    $status = $home['submission_status'];
    expect($status['waived'])->toBe(1)
        ->and($status['expected'])->toBe($before['expected'] - 1)
        ->and($status['not_due'])->toBe($before['not_due'] - 1)
        ->and($status['on_time'])->toBe(2)
        ->and(collect($status['by_zone'])->firstWhere('zone_id', $kyanja->zone_id)['waived'])->toBe(1)
        ->and($status['by_department'][0]['waived'])->toBe(1);
    $summary = collect($home['period_summaries'])->firstWhere('form_key', 'secretary_stats_q');
    expect($summary['waived'])->toBe(1)
        ->and($summary['expected'])->toBe($before['expected'] - 1);
});

test('the place ids must exist and agree: 404 and 422 (L222.4, G5)', function () {
    /** @var TestCase $this */
    [$makerere, $alpha, , $masaka] = p8hWorld();
    $president = $this->makeUser('president');
    $get = fn (string $query) => $this->getJson('/api/v1/dashboard?'.$query, p8hH($president));

    $get('zone=999999')->assertNotFound()->assertJsonPath('error.code', 'not_found');
    $get('district=999999')->assertNotFound();
    $get('church=999999')->assertNotFound();
    $get('zone=abc')->assertStatus(422)->assertJsonPath('error.details.0.field', 'zone');
    $get('year=1999&range=year')->assertStatus(422);
    $get("district={$masaka->id}&church={$alpha->id}")->assertStatus(422)
        ->assertJsonPath('error.code', 'church_not_in_district')->assertJsonPath('error.details.field', 'church');
    $get("zone={$masaka->zone_id}&district={$makerere->id}")->assertStatus(422)
        ->assertJsonPath('error.code', 'district_not_in_zone')->assertJsonPath('error.details.field', 'district');
    $get("zone={$masaka->zone_id}&church={$alpha->id}")->assertStatus(422)->assertJsonPath('error.code', 'district_not_in_zone');
    $get("zone={$makerere->zone_id}&district={$makerere->id}&church={$alpha->id}")->assertOk()->assertJsonPath('context.level', 'church');

    // Another view checks the zone too (G5) and ignores the district and the church.
    $pastor = $this->makeUser('district_pastor', $makerere);
    $this->getJson('/api/v1/dashboard?zone=999999', p8hH($pastor))->assertNotFound();
    $this->getJson("/api/v1/dashboard?district={$masaka->id}", p8hH($pastor))->assertOk()->assertJsonPath('role_view', 'district');
});

test('the district Home keeps its view and takes range=year too (L222.2)', function () {
    /** @var TestCase $this */
    [$makerere, $alpha] = p8hWorld();
    $pastor = $this->makeUser('district_pastor', $makerere);

    $home = $this->getJson('/api/v1/dashboard?range=year', p8hH($pastor))->assertOk()->json();
    expect($home['role_view'])->toBe('district')
        ->and($home['context']['year'])->toBe(2026)
        ->and($home['context'])->not->toHaveKey('level')
        ->and(p8hKpis($home)['membership'])->not->toHaveKey('place')
        ->and(p8hKpis($home)['tithe']['value'])->toEqual(850000)
        ->and(collect($home['tithe_by_church'])->firstWhere('church_id', $alpha->id)['received'])->toEqual(500000);
});

test('the zone view counts a waived district apart: its row, its form status and the donut by form and by zone (L230.1, L234.2)', function () {
    /** @var TestCase $this */
    [$makerere] = p8hWorld();
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $makerere->zone_id);
    $wakiso = $this->district('Wakiso');
    $before = $this->getJson('/api/v1/dashboard', p8hH($leader))->assertOk()->json();
    expect($before['role_view'])->toBe('zone');
    // Wakiso sent neither statistics report: Q3 (the latest quarter ending in the year so far) and Q4 (the latest started) are waived.
    foreach ([3, 4] as $number) {
        p8hIn(fn () => PeriodWaiver::query()->create([
            'form_id' => Form::query()->where('key', 'secretary_stats_q')->value('id'), 'period_id' => p8hQuarter(2026, $number)->id,
            'subject_type' => 'district', 'district_id' => $wakiso->id, 'reason' => 'Merged with Makerere',
            'granted_by' => $leader->id, 'granted_at' => now(),
        ]));
    }
    $after = $this->getJson('/api/v1/dashboard', p8hH($leader))->assertOk()->json();

    // districts[]: the latest started periods (Q4).
    $row = fn (array $home) => collect($home['districts'])->firstWhere('id', $wakiso->id);
    expect($row($before)['waived'])->toBe(0)
        ->and($row($after))->toMatchArray(['waived' => 1, 'expected' => $row($before)['expected'] - 1, 'submitted' => $row($before)['submitted']]);

    // district_status: the form keeps its status, is marked and counted apart (Q3).
    $status = fn (array $home) => collect($home['district_status'])->firstWhere('district.id', $wakiso->id);
    $entry = fn (array $home) => collect($status($home)['forms'])->firstWhere('key', 'secretary_stats_q');
    $state = $entry($before)['status'];
    expect($entry($before))->toMatchArray(['waived' => false, 'period' => ['id' => p8hQuarter(2026, 3)->id, 'label' => 'Q3 2026', 'due_on' => $entry($before)['period']['due_on']]])
        ->and($state)->toBeIn(['missing', 'not_due'])
        ->and($entry($after))->toMatchArray(['status' => $state, 'waived' => true, 'submission_id' => null])
        ->and($status($after)['waived'])->toBe(1)
        ->and($status($after)[$state])->toBe($status($before)[$state] - 1);

    // submission_status over the year so far (Q1 to Q3): by form and by zone.
    $byForm = fn (array $home) => collect($home['submission_status']['by_form'])->firstWhere('form_key', 'secretary_stats_q');
    $byZone = fn (array $home) => collect($home['submission_status']['by_zone'])->firstWhere('zone_id', $makerere->zone_id);
    expect($byForm($after))->toMatchArray(['waived' => 1, 'expected' => $byForm($before)['expected'] - 1, $state => $byForm($before)[$state] - 1,
        'on_time' => $byForm($before)['on_time']])
        ->and($byZone($after))->toMatchArray(['waived' => 1, 'expected' => $byZone($before)['expected'] - 1])
        ->and($after['submission_status']['waived'])->toBe(1)
        ->and($after['submission_status']['expected'])->toBe($before['submission_status']['expected'] - 1);
});

test('a fiscal year that starts in July: its label, the year so far, its quarters, the year before and a past year whole (L222.5, L230.4, L234.3)', function () {
    /** @var TestCase $this */
    p8hIn(fn () => Setting::query()->updateOrCreate(['key' => 'calendar.fiscal_year_start_month'], ['value' => ['history' => [['value' => 7, 'from' => null]]]]));
    $quarter = fn (int $year, int $number) => p8hIn(fn () => Period::query()->create([
        'cycle' => 'quarterly', 'year' => $year, 'number' => $number, 'label' => "Q{$number} {$year}",
        'starts_on' => sprintf('%04d-%02d-01', $year, $number * 3 - 2),
        'ends_on' => CarbonImmutable::create($year, $number * 3, 1)->endOfMonth()->toDateString(),
        'due_on' => CarbonImmutable::create($year, $number * 3, 1)->endOfMonth()->addDays(10)->toDateString(),
    ]));
    // 2025's quarters are not generated in the suite; the year before needs them.
    [$q2y25, $q3y25, $q4y25] = [$quarter(2025, 2), $quarter(2025, 3), $quarter(2025, 4)];
    $makerere = $this->district('Makerere');
    $alpha = p8hChurch($makerere, 'Alpha Church');
    // Membership 83, 87, 93, then 97 at the end of June 2026, 102, 110; baptisms 3, 4, 6, 2, 5, 8.
    foreach ([[$q2y25, 80, 3], [$q3y25, 83, 4], [$q4y25, 87, 6], [p8hQuarter(2026, 2), 95, 2], [p8hQuarter(2026, 3), 97, 5], [p8hQuarter(2026, 4), 102, 8]] as [$period, $opening, $baptisms]) {
        p8hSend('secretary_stats_q', $period, $makerere, p8hStats([[$alpha, $opening, $baptisms]]));
    }
    // Tithe received by month (the quarters' third months show where a window stops).
    foreach ([[$q3y25, [10000, 10000, 10000]], [$q4y25, [1000, 2000, 4000]], [p8hQuarter(2026, 3), [100, 100, 100]], [p8hQuarter(2026, 4), [10, 20, 40]]] as [$period, $months]) {
        p8hSend('church_tithe_q', $period, $makerere, p8hTithe([[$alpha, array_map(fn (int $m) => [$m, 0], $months), 0]]));
    }
    $president = $this->makeUser('president');

    $home = $this->getJson('/api/v1/dashboard?range=year', p8hH($president))->assertOk()->json();
    $kpis = p8hKpis($home);
    // The current fiscal year so far: July to November 2026, anchored on November (Q4 2026).
    expect($home['context'])->toMatchArray(['year' => 2026, 'range' => 'year', 'month' => '2026-11',
        'window' => ['from' => '2026-07-01', 'to' => '2026-11-30'], 'period' => ['id' => p8hQuarter(2026, 4)->id, 'label' => 'Q4 2026']])
        ->and($home['context']['years'])->toBe([
            ['year' => 2026, 'label' => 'Jul 2026 – Jun 2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30'],
            ['year' => 2025, 'label' => 'Jul 2025 – Jun 2026', 'starts_on' => '2025-07-01', 'ends_on' => '2026-06-30'],
            ['year' => 2024, 'label' => 'Jul 2024 – Jun 2025', 'starts_on' => '2024-07-01', 'ends_on' => '2025-06-30'],
        ])
        ->and(collect($home['context']['quarters'])->pluck('label')->all())->toBe(['Q3 2026', 'Q4 2026'])
        ->and($kpis['membership'])->toMatchArray(['range' => 'year', 'from' => '2026-07-01', 'to' => '2026-11-30'])
        // Membership at the end of the anchor's quarter, against the end of the fiscal year before (30 June 2026).
        ->and($kpis['membership']['value'])->toEqual(110)
        ->and($kpis['membership']['previous'])->toEqual(97)
        // The year before is July to November 2025: Q3 and Q4 2025, never Q2 2025.
        ->and($kpis['baptisms']['value'])->toEqual(13)
        ->and($kpis['baptisms']['previous'])->toEqual(10)
        // Tithe: Q3 whole, then October and November (December is after the window), the same a year before.
        ->and($kpis['tithe']['value'])->toEqual(300 + 10 + 20)
        ->and($kpis['tithe']['previous'])->toEqual(30000 + 1000 + 2000);

    // A past fiscal year counts whole, anchored on its last month (June 2026, Q2 2026).
    $past = $this->getJson('/api/v1/dashboard?range=year&year=2025', p8hH($president))->assertOk()->json();
    $kpis = p8hKpis($past);
    expect($past['context'])->toMatchArray(['year' => 2025, 'month' => '2026-06',
        'window' => ['from' => '2025-07-01', 'to' => '2026-06-30'], 'period' => ['id' => p8hQuarter(2026, 2)->id, 'label' => 'Q2 2026']])
        ->and(collect($past['context']['quarters'])->pluck('label')->all())->toBe(['Q3 2025', 'Q4 2025', 'Q1 2026', 'Q2 2026'])
        ->and($kpis['membership']['value'])->toEqual(97)
        ->and($kpis['membership']['previous'])->toEqual(83)
        ->and($kpis['baptisms']['value'])->toEqual(4 + 6 + 2)
        ->and($kpis['baptisms']['previous'])->toEqual(3)
        ->and($kpis['tithe']['value'])->toEqual(30000 + 7000);
});

test('range=year takes no month and no period, on every view (L234.8)', function () {
    /** @var TestCase $this */
    $makerere = $this->district('Makerere');
    $director = $this->makeUser('departmental_director');
    $this->postToUnit($director, 'youth_chaplaincy_music');
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $makerere->zone_id);
    $q4 = p8hQuarter(2026, 4)->id;
    $users = ['conference' => $this->makeUser('president'), 'district' => $this->makeUser('district_pastor', $makerere), 'department' => $director, 'zone' => $leader];

    foreach ($users as $view => $user) {
        foreach (['range=year&month=2026-10', "range=year&period={$q4}", 'range=year&year=2026&month=2026-10'] as $query) {
            $this->getJson('/api/v1/dashboard?'.$query, p8hH($user))->assertStatus(422)
                ->assertJsonPath('error.code', 'validation_failed')->assertJsonPath('error.details.0.field', 'range');
        }
        $this->getJson('/api/v1/dashboard?range=year', p8hH($user))->assertOk()->assertJsonPath('role_view', $view);
    }
    // A card's own year range keeps its anchor month.
    $this->getJson('/api/v1/dashboard?range_tithe=year&month=2026-10', p8hH($users['district']))->assertOk()->assertJsonPath('context.month', '2026-10');
});
