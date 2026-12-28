<?php

use App\Models\District;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\PeriodWaiver;
use App\Models\Submission;
use App\Models\User;
use App\Services\ReportingRules;
use App\Services\Structure\StructureTimeline;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/*
 * Phase 8 routed cards (L224, L230.1): GET /reports/routed gives one card per form each of the
 * caller's offices receives, as the routing settings say, with the latest started period's counts
 * (waived districts apart) and the five latest reports; an office that owns no published form is
 * marked for its "not ready yet" card; a caller with no unit posting gets no offices. A period
 * before the reporting start date (L215.2) or one the form is not open for (L211.4) counts only
 * the subjects with a report (L234.9).
 * The suite's date is 15 November 2026: the latest started quarter is Q4 2026, the month November.
 */

function p8rH(User $user): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();
    StructureTimeline::forget();
    app()->forgetInstance(ReportingRules::class);

    return test()->tokenHeaders($user);
}

function p8rIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

/** Every form live since before 2026, so each period of the year is owed. */
function p8rLiveAllYear(): void
{
    p8rIn(fn () => FormVersion::query()->whereNotNull('published_at')->update(['published_at' => '2025-12-01 08:00:00']));
}

function p8rPeriod(string $cycle, int $year, int $number): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', $cycle)->where('year', $year)->where('number', $number)->firstOrFail();
}

function p8rSent(string $formKey, Period $period, District $district, bool $late = false, string $at = '2026-11-10 09:00:00'): Submission
{
    return p8rIn(function () use ($formKey, $period, $district, $late, $at) {
        $form = Form::query()->where('key', $formKey)->firstOrFail();

        return Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => $period->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => 'submitted', 'is_late' => $late, 'submitted_at' => $at, 'first_submitted_at' => $at,
            'reference_no' => "P8R-{$formKey}-{$period->id}-{$district->id}",
        ]);
    });
}

/** @return Collection<string, array<string, mixed>> the office's cards by form key */
function p8rCards(array $answer, string $unitKey): Collection
{
    return collect(collect($answer['offices'])->firstWhere('unit.key', $unitKey)['cards'] ?? [])->keyBy('form.key');
}

test('each office gets one card per form it receives, as the routing says, with its sections (L224.1)', function () {
    /** @var TestCase $this */
    p8rLiveAllYear();
    $president = $this->getJson('/api/v1/reports/routed', p8rH($this->makeUser('president')))->assertOk()->json();
    $secretary = $this->getJson('/api/v1/reports/routed', p8rH($this->makeUser('executive_secretary')))->assertOk()->json();
    $treasurer = $this->getJson('/api/v1/reports/routed', p8rH($this->makeUser('executive_treasurer')))->assertOk()->json();

    expect($president['offices'])->toHaveCount(1)
        ->and($president['offices'][0]['unit'])->toMatchArray(['key' => 'president', 'kind' => 'office'])
        ->and($president['offices'][0]['owns_published_form'])->toBeTrue()
        ->and(p8rCards($president, 'president')->keys()->sort()->values()->all())->toBe(['church_monthly', 'district_monthly'])
        ->and(p8rCards($president, 'president')['district_monthly']['sections'])->toBeNull()
        ->and(p8rCards($secretary, 'executive_secretary')->keys()->sort()->values()->all())->toBe(['district_monthly', 'secretary_stats_q'])
        ->and(p8rCards($secretary, 'executive_secretary')['district_monthly']['sections'])->toBe(['a', 'f', 'i'])
        ->and(p8rCards($secretary, 'executive_secretary')['secretary_stats_q']['sections'])->toBeNull()
        // The treasurer only sees land_q and monthly_financial (Seen by): no card for them.
        ->and(p8rCards($treasurer, 'executive_treasurer')->keys()->all())->toBe(['district_monthly'])
        ->and(p8rCards($treasurer, 'executive_treasurer')['district_monthly']['sections'])->toBe(['a', 'e'])
        // L224.2: the treasurer's own report is built in phase 11.
        ->and($treasurer['offices'][0]['owns_published_form'])->toBeFalse();
    $card = p8rCards($president, 'president')['district_monthly'];
    expect($card['form'])->toMatchArray(['key' => 'district_monthly', 'cycle' => 'monthly'])
        ->and($card['form'])->toHaveKeys(['title', 'display_name'])
        ->and($card['period'])->toMatchArray(['id' => p8rPeriod('monthly', 2026, 11)->id, 'ends_on' => '2026-11-30']);

    // No unit posting, no offices.
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $this->getJson('/api/v1/reports/routed', p8rH($pastor))->assertOk()->assertExactJson(['offices' => []]);
});

test('a card counts its latest period by the roster rule, waived districts apart, and lists the five latest reports (L224.1, L230.1)', function () {
    /** @var TestCase $this */
    p8rLiveAllYear();
    $secretary = $this->makeUser('executive_secretary');
    $q4 = p8rPeriod('quarterly', 2026, 4);
    $q3 = p8rPeriod('quarterly', 2026, 3);
    p8rSent('secretary_stats_q', $q4, $this->district('Makerere'), at: '2026-11-12 09:00:00');
    p8rSent('secretary_stats_q', $q4, $this->district('Masaka'), late: true, at: '2026-11-13 09:00:00');
    $older = collect(['Wakiso', 'Nansana', 'Kyanja', 'Entebbe'])->map(fn (string $name, int $i) => p8rSent('secretary_stats_q', $q3, $this->district($name), at: '2026-10-0'.($i + 1).' 09:00:00'));
    $returned = p8rSent('secretary_stats_q', $q4, $this->district('Kawempe'));
    p8rIn(fn () => $returned->forceFill(['status' => 'returned'])->save());
    p8rIn(fn () => PeriodWaiver::query()->create([
        'form_id' => $returned->form_id, 'period_id' => $q4->id, 'subject_type' => 'district', 'district_id' => $this->district('Bunga')->id,
        'reason' => 'Merged', 'granted_by' => $secretary->id, 'granted_at' => now(),
    ]));

    $card = p8rCards($this->getJson('/api/v1/reports/routed', p8rH($secretary))->assertOk()->json(), 'executive_secretary')['secretary_stats_q'];
    $listed = count(StructureTimeline::listedDistrictIds('2026-10-01', $this->cuc()->id));
    expect($card['period'])->toMatchArray(['id' => $q4->id, 'label' => 'Q4 2026'])
        ->and($card['counts'])->toBe(['expected' => $listed - 1, 'sent' => 1, 'late' => 1, 'not_submitted' => 0,
            'not_due' => $listed - 3, 'waived' => 1, 'returned' => 1])
        ->and(collect($card['latest'])->pluck('reference_no')->all())->toBe([
            "P8R-secretary_stats_q-{$q4->id}-{$this->district('Masaka')->id}",
            "P8R-secretary_stats_q-{$q4->id}-{$this->district('Makerere')->id}",
            $older[3]->reference_no, $older[2]->reference_no, $older[1]->reference_no,
        ])
        ->and($card['latest'][0])->toMatchArray(['display_status' => 'late', 'subject' => ['type' => 'district', 'id' => $this->district('Masaka')->id, 'name' => 'Masaka']])
        ->and($card['latest'][0])->not->toHaveKey('form');
});

/** The Executive Secretary's statistics card for Q4 2026, with Makerere's report sent and Bunga waived. */
function p8rStatsCard(TestCase $t, User $secretary): array
{
    return p8rCards($t->getJson('/api/v1/reports/routed', p8rH($secretary))->assertOk()->json(), 'executive_secretary')['secretary_stats_q'];
}

function p8rOnlyTheSent(TestCase $t, User $secretary): void
{
    $card = p8rStatsCard($t, $secretary);
    expect($card['period']['label'])->toBe('Q4 2026')
        ->and($card['counts'])->toBe(['expected' => 1, 'sent' => 1, 'late' => 0, 'not_submitted' => 0, 'not_due' => 0, 'waived' => 0, 'returned' => 0])
        ->and($card['latest'])->toHaveCount(1);
}

/** Makerere sends its Q4 2026 statistics, Bunga is waived: while Q4 is owed, many are expected and one waived. */
function p8rQ4World(TestCase $t, User $secretary, District $makerere, District $bunga): void
{
    p8rLiveAllYear();
    $q4 = p8rPeriod('quarterly', 2026, 4);
    $sent = p8rSent('secretary_stats_q', $q4, $makerere);
    p8rIn(fn () => PeriodWaiver::query()->create([
        'form_id' => $sent->form_id, 'period_id' => $q4->id, 'subject_type' => 'district', 'district_id' => $bunga->id,
        'reason' => 'Merged', 'granted_by' => $secretary->id, 'granted_at' => now(),
    ]));
    $open = p8rStatsCard($t, $secretary)['counts'];
    expect($open['expected'])->toBeGreaterThan(1)->and($open['waived'])->toBe(1);
}

test('a card\'s period before the reporting start date counts only the subjects with a report, waivers included (L215.2, L234.9)', function () {
    /** @var TestCase $this */
    $secretary = $this->makeUser('executive_secretary');
    p8rQ4World($this, $secretary, $this->district('Makerere'), $this->district('Bunga'));
    // Reporting starts in 2027: Q4 2026 is owed by nobody, so nobody is missing and nobody is waived.
    Settings::instance()->write($this->cuc()->id, 'reporting.starts_on', '2027-01-01');

    p8rOnlyTheSent($this, $secretary);
});

test('a card\'s period the form is not open for counts only the subjects with a report: retired, or before its first version applies (L211.4, L234.9)', function () {
    /** @var TestCase $this */
    $secretary = $this->makeUser('executive_secretary');
    p8rQ4World($this, $secretary, $this->district('Makerere'), $this->district('Bunga'));
    $form = p8rIn(fn () => Form::query()->where('key', 'secretary_stats_q')->firstOrFail());

    // Retired from Q4's first day: the form is closed for Q4, its card stays for the reports sent.
    p8rIn(fn () => $form->forceFill(['status' => Form::STATUS_RETIRED, 'retired_from' => '2026-10-01'])->save());
    p8rOnlyTheSent($this, $secretary);

    // Published again, but its first version applies only from 2027 (L201).
    p8rIn(fn () => $form->forceFill(['status' => Form::STATUS_PUBLISHED, 'retired_from' => null])->save());
    p8rIn(fn () => FormVersion::query()->where('form_id', $form->id)->whereNotNull('published_at')->update(['applies_from' => '2027-01-01']));
    p8rOnlyTheSent($this, $secretary);
});
