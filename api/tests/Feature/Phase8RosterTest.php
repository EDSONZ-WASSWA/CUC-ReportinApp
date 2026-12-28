<?php

use App\Models\Conference;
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
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/*
 * Phase 8 roster for officers (L225, L230): an officer may give neither a unit nor a department;
 * `unit=received` keeps the forms the office receives; a waived entry keeps its status, carries its
 * waiver and is counted apart; `can_waive` says who may waive or undo (recipients with
 * reports.waive, directors too), and the waiver endpoints refuse anyone else. The roster's Excel
 * export prints display names and never lateness, refuses a late-only selection and is rate
 * limited. The list export prints the display name too (G3). A second waiver for one entry answers
 * 409 already_waived, and another conference's period is not found (L234.4). A recipient may waive
 * an entry not yet due: it is then counted as waived, no longer as not due (L235.5).
 * The suite's date is 15 November 2026: Q3 2026 is past due, Q4 2026 not yet due.
 */

function p8tH(User $user): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();
    StructureTimeline::forget();
    app()->forgetInstance(ReportingRules::class);

    return test()->tokenHeaders($user);
}

function p8tIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p8tLiveAllYear(): void
{
    p8tIn(fn () => FormVersion::query()->whereNotNull('published_at')->update(['published_at' => '2025-12-01 08:00:00']));
}

function p8tQ3(): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 3)->firstOrFail();
}

function p8tForm(string $key): Form
{
    return p8tIn(fn () => Form::query()->where('key', $key)->firstOrFail());
}

function p8tSent(string $formKey, District $district, bool $late = false): Submission
{
    return p8tIn(function () use ($formKey, $district, $late) {
        $form = Form::query()->where('key', $formKey)->firstOrFail();

        return Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => p8tQ3()->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => 'submitted', 'is_late' => $late, 'submitted_at' => '2026-10-20 07:30:00', 'first_submitted_at' => '2026-10-20 07:30:00',
            'reference_no' => "P8T-{$formKey}-{$district->id}",
        ]);
    });
}

/** The roster entries of one form for one district. */
function p8tEntries(array $roster, string $formKey, int $districtId): Collection
{
    return collect($roster['zones'])->flatMap(fn ($z) => $z['districts'])->where('id', $districtId)
        ->flatMap(fn ($d) => $d['forms'])->where('form.key', $formKey)->values();
}

function p8tRoster(TestCase $t, User $user, string $query = 'unit=received'): array
{
    return $t->getJson('/api/v1/submissions/roster?quarter=2026-Q3&'.$query, p8tH($user))->assertOk()->json();
}

function p8tWaive(TestCase $t, User $user, District $district): TestResponse
{
    return $t->postJson('/api/v1/waivers', ['form_id' => p8tForm('secretary_stats_q')->id, 'period_id' => p8tQ3()->id,
        'subject_type' => 'district', 'subject_id' => $district->id, 'reason' => 'The district merged this quarter'], p8tH($user));
}

/** @return list<list<mixed>> the sheet's rows, headings first */
function p8tSheet(TestResponse $response): array
{
    return IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray();
}

test('an officer may give neither a unit nor a department; unit=received keeps the forms the office receives (L225.1)', function () {
    /** @var TestCase $this */
    p8tLiveAllYear();
    $all = p8tRoster($this, $this->makeUser('president'), '');
    expect(collect($all['forms'])->pluck('key'))->toContain('secretary_stats_q')->toContain('district_monthly')->toContain('sabbath_school_q')
        ->and($all['forms'][0])->toHaveKeys(['id', 'key', 'title', 'display_name', 'cycle', 'department']);

    $director = $this->makeUser('departmental_director');
    $this->postToUnit($director, 'youth_chaplaincy_music');
    $this->getJson('/api/v1/submissions/roster?quarter=2026-Q3', p8tH($director))->assertStatus(422)
        ->assertJsonPath('error.details.0.field', 'unit');

    // The Executive Treasurer receives district_monthly (sections a, e) and only sees land_q and monthly_financial.
    $treasurer = $this->makeUser('executive_treasurer');
    $received = collect(p8tRoster($this, $treasurer)['forms'])->pluck('key')->all();
    $mine = collect(p8tRoster($this, $treasurer, 'unit=mine')['forms'])->pluck('key')->all();
    expect($received)->toBe(['district_monthly'])
        ->and($mine)->toContain('district_monthly')
        ->and(count($mine))->toBeGreaterThan(1);
    // The list takes it too.
    $list = $this->getJson('/api/v1/submissions?unit=received', p8tH($treasurer))->assertOk();
    expect(collect($list->json('data'))->pluck('form.key')->unique()->diff(['district_monthly'])->all())->toBe([]);
    $this->getJson('/api/v1/submissions?unit=other', p8tH($treasurer))->assertStatus(422);
});

test('a waived entry keeps its status, carries its waiver and is counted apart; recipients waive and undo, nobody else (L225.5, L230)', function () {
    /** @var TestCase $this */
    p8tLiveAllYear();
    $secretary = $this->makeUser('executive_secretary');
    $makerere = $this->district('Makerere');
    $kyanja = $this->district('Kyanja');
    $masaka = $this->district('Masaka');
    p8tSent('secretary_stats_q', $makerere, late: true);
    $before = p8tRoster($this, $secretary)['totals'];

    $waiver = p8tWaive($this, $secretary, $kyanja)->assertCreated()->json('waiver');
    $roster = p8tRoster($this, $secretary);
    $kyanjaEntry = p8tEntries($roster, 'secretary_stats_q', $kyanja->id)->first();
    expect($kyanjaEntry)->toMatchArray(['status' => 'not_submitted', 'can_waive' => true, 'submission_id' => null])
        ->and($kyanjaEntry['waiver'])->toMatchArray(['id' => $waiver['id'], 'reason' => 'The district merged this quarter',
            'by' => ['id' => $secretary->id, 'name' => $secretary->name]])
        ->and($kyanjaEntry['waiver']['at'])->toEndWith('+03:00') // the conference's time (Africa/Kampala)
        ->and($kyanjaEntry['form']['id'])->toBe(p8tForm('secretary_stats_q')->id)
        ->and(p8tEntries($roster, 'secretary_stats_q', $masaka->id)->first())->toMatchArray(['status' => 'not_submitted', 'waiver' => null, 'can_waive' => true])
        ->and(p8tEntries($roster, 'secretary_stats_q', $makerere->id)->first())->toMatchArray(['status' => 'late', 'waiver' => null, 'can_waive' => false])
        ->and($roster['totals'])->toMatchArray([
            'expected' => $before['expected'] - 1, 'not_submitted' => $before['not_submitted'] - 1,
            'waived' => $before['waived'] + 1, 'late' => $before['late'], 'returned' => 0,
        ]);
    $kyanjaCounts = collect($roster['zones'])->flatMap(fn ($z) => $z['districts'])->firstWhere('id', $kyanja->id)['counts'];
    expect($kyanjaCounts['waived'])->toBe(1);
    // The status filter keeps a waived entry under its status.
    expect(p8tEntries(p8tRoster($this, $secretary, 'unit=received&status=not_submitted'), 'secretary_stats_q', $kyanja->id))->toHaveCount(1);

    // The President sees the waiver but receives no secretary_stats_q: no waive right on it (D64).
    $president = $this->makeUser('president');
    $officer = p8tRoster($this, $president, '');
    expect(p8tEntries($officer, 'secretary_stats_q', $kyanja->id)->first())->toMatchArray(['can_waive' => false])
        ->and(p8tEntries($officer, 'secretary_stats_q', $kyanja->id)->first()['waiver']['id'])->toBe($waiver['id'])
        ->and(p8tEntries($officer, 'district_monthly', $masaka->id)->firstWhere('status', 'not_submitted')['can_waive'])->toBeTrue();
    p8tWaive($this, $president, $masaka)->assertForbidden();
    $this->deleteJson("/api/v1/waivers/{$waiver['id']}", [], p8tH($president))->assertForbidden();
    p8tWaive($this, $this->makeUser('district_pastor', $masaka), $masaka)->assertForbidden();

    // Directors too: a recipient director may waive their form's entries.
    $director = $this->makeUser('departmental_director');
    $this->postToUnit($director, 'youth_chaplaincy_music');
    $youth = collect(p8tRoster($this, $director)['zones'])->flatMap(fn ($z) => $z['districts'])->flatMap(fn ($d) => $d['forms'])
        ->firstWhere('status', 'not_submitted');
    expect($youth['can_waive'])->toBeTrue();

    // Undo: the entry is not submitted again.
    $this->deleteJson("/api/v1/waivers/{$waiver['id']}", [], p8tH($secretary))->assertOk();
    $after = p8tRoster($this, $secretary);
    expect(p8tEntries($after, 'secretary_stats_q', $kyanja->id)->first())->toMatchArray(['status' => 'not_submitted', 'waiver' => null, 'can_waive' => true])
        ->and($after['totals'])->toMatchArray(['expected' => $before['expected'], 'waived' => $before['waived']]);
});

test('the roster export: its columns, display names, Submitted for a late report, Waived, and no lateness anywhere (L225.3, D53)', function () {
    /** @var TestCase $this */
    p8tLiveAllYear();
    $secretary = $this->makeUser('executive_secretary');
    $makerere = $this->district('Makerere');
    $kyanja = $this->district('Kyanja');
    $sent = p8tSent('secretary_stats_q', $makerere, late: true);
    p8tIn(fn () => $sent->forceFill(['received_at' => '2026-10-21 06:00:00'])->save());
    p8tWaive($this, $secretary, $kyanja)->assertCreated();
    $display = p8tIn(fn () => p8tForm('secretary_stats_q')->displayName());

    $response = $this->get('/api/v1/submissions/roster.xlsx?quarter=2026-Q3&unit=received', p8tH($secretary))->assertOk();
    $rows = p8tSheet($response);
    expect($rows[0])->toBe(['Zone', 'District', 'Form', 'Period', 'Due on', 'Status', 'Reference', 'Submitted at', 'Received at']);
    $byDistrict = collect(array_slice($rows, 1))->filter(fn ($r) => $r[2] === $display)->keyBy(1);
    expect($byDistrict['Makerere'])->toBe(['Central Kampala Zone', 'Makerere', $display, 'Q3 2026', $byDistrict['Makerere'][4], 'Submitted',
        $sent->reference_no, '2026-10-20 10:30', '2026-10-21 09:00'])
        ->and($byDistrict['Kyanja'][5])->toBe('Waived')
        ->and($byDistrict['Masaka'][5])->toBe('Not submitted')
        ->and($byDistrict['Masaka'][6])->toBeEmpty();
    $words = collect($rows)->flatten()->filter(fn ($v) => is_string($v))->map(fn ($v) => strtolower($v));
    expect($words->contains(fn ($v) => str_contains($v, 'late') || str_contains($v, 'on time')))->toBeFalse();

    // sent keeps every sent report, late ones too; late alone is refused.
    $sentOnly = p8tSheet($this->get('/api/v1/submissions/roster.xlsx?quarter=2026-Q3&unit=received&status=sent', p8tH($secretary))->assertOk());
    expect(collect(array_slice($sentOnly, 1))->pluck(1)->all())->toBe(['Makerere']);
    $this->getJson('/api/v1/submissions/roster.xlsx?quarter=2026-Q3&unit=received&status=late', p8tH($secretary))->assertStatus(422)
        ->assertJsonPath('error.code', 'late_not_exportable')->assertJsonPath('error.details.field', 'status');
    // reports.export is needed.
    $this->getJson('/api/v1/submissions/roster.xlsx?quarter=2026-Q3&unit=received', p8tH($this->makeUser('delegated_user')))->assertForbidden();
});

test('the roster export shares the compiled files limit: 10 a minute per user (L225.3, L211.7)', function () {
    /** @var TestCase $this */
    $secretary = $this->makeUser('executive_secretary');
    $headers = p8tH($secretary);
    foreach (range(1, 10) as $i) {
        $this->get('/api/v1/submissions/roster.xlsx?quarter=2026-Q3&unit=received&status=sent', $headers)->assertOk();
    }
    $this->getJson('/api/v1/submissions/roster.xlsx?quarter=2026-Q3&unit=received&status=sent', $headers)->assertStatus(429);
});

test('the list export prints the form\'s display name, not its key (G3, L213.1)', function () {
    /** @var TestCase $this */
    p8tSent('secretary_stats_q', $this->district('Makerere'));
    $display = p8tIn(fn () => p8tForm('secretary_stats_q')->displayName());
    $rows = p8tSheet($this->get('/api/v1/submissions/export.xlsx', p8tH($this->makeUser('president')))->assertOk());
    $row = collect($rows)->firstWhere(0, 'P8T-secretary_stats_q-'.$this->district('Makerere')->id);
    expect($rows[0][1])->toBe('Form')
        ->and($row[1])->toBe($display)
        ->and($row[1])->not->toBe('secretary_stats_q');
});

test('form= narrows the roster and its export to one readable form, with unit and department, else 404 (L231.8)', function () {
    /** @var TestCase $this */
    p8tLiveAllYear();
    $secretary = $this->makeUser('executive_secretary');
    p8tSent('secretary_stats_q', $this->district('Makerere'));
    $display = p8tIn(fn () => p8tForm('secretary_stats_q')->displayName());
    $listed = count(StructureTimeline::listedDistrictIds('2026-07-01', $this->cuc()->id));

    $roster = p8tRoster($this, $secretary, 'unit=received&form=secretary_stats_q');
    expect(collect($roster['forms'])->pluck('key')->all())->toBe(['secretary_stats_q'])
        ->and(collect($roster['zones'])->flatMap(fn ($z) => $z['districts'])->flatMap(fn ($d) => $d['forms'])->pluck('form.key')->unique()->values()->all())
        ->toBe(['secretary_stats_q'])
        ->and($roster['totals'])->toMatchArray(['expected' => $listed, 'sent' => 1, 'not_submitted' => $listed - 1]);
    // It combines with unit: a form the office does not receive leaves nothing.
    $none = p8tRoster($this, $secretary, 'unit=received&form=sabbath_school_q');
    expect($none['forms'])->toBe([])->and($none['totals']['expected'])->toBe(0);
    $this->getJson('/api/v1/submissions/roster?quarter=2026-Q3&form=no_such_form', p8tH($this->makeUser('president')))->assertNotFound();
    $this->getJson('/api/v1/submissions/roster?quarter=2026-Q3&form=Bad-Key', p8tH($secretary))->assertStatus(422);

    $rows = p8tSheet($this->get('/api/v1/submissions/roster.xlsx?quarter=2026-Q3&unit=received&form=secretary_stats_q', p8tH($secretary))->assertOk());
    expect(collect(array_slice($rows, 1))->pluck(2)->unique()->values()->all())->toBe([$display])
        ->and(count($rows) - 1)->toBe($listed);
    $this->getJson('/api/v1/submissions/roster.xlsx?quarter=2026-Q3&unit=received&form=no_such_form', p8tH($secretary))->assertNotFound();
});

test('a second waiver for one entry answers 409 already_waived, and another conference\'s period is not found (L234.4)', function () {
    /** @var TestCase $this */
    p8tLiveAllYear();
    $kyanja = $this->district('Kyanja');
    $president = $this->makeUser('president');
    $secretary = $this->makeUser('executive_secretary');
    // district_monthly goes to both: the President whole, the Executive Secretary sections a, f and i.
    $september = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('year', 2026)->where('number', 9)->firstOrFail();
    $form = p8tForm('district_monthly');
    $body = ['form_id' => $form->id, 'period_id' => $september->id, 'subject_type' => 'district', 'subject_id' => $kyanja->id, 'reason' => 'Merged this month'];
    $live = fn () => p8tIn(fn () => PeriodWaiver::query()->where('form_id', $form->id)->where('period_id', $september->id)->where('district_id', $kyanja->id)->count());

    $first = $this->postJson('/api/v1/waivers', $body, p8tH($president))->assertCreated()->json('waiver');
    $this->postJson('/api/v1/waivers', $body, p8tH($secretary))->assertStatus(409)
        ->assertJsonPath('error.code', 'already_waived')->assertJsonPath('error.message', __('cuc.errors.already_waived'));
    // The old body names the same entry.
    $this->postJson('/api/v1/waivers', ['form_id' => $form->id, 'period_id' => $september->id, 'district_id' => $kyanja->id, 'reason' => 'Again'], p8tH($president))
        ->assertStatus(409)->assertJsonPath('error.code', 'already_waived');
    expect($live())->toBe(1);

    // Undone, it may be waived again.
    $this->deleteJson("/api/v1/waivers/{$first['id']}", [], p8tH($secretary))->assertOk();
    $this->postJson('/api/v1/waivers', $body, p8tH($secretary))->assertCreated();
    expect($live())->toBe(1);

    // Another conference's period is not found, as any id of another conference; an id that is no period stays a 422.
    $other = Conference::query()->create(['name' => 'Other Conference P8T', 'slug' => 'other-p8t']);
    $foreign = app(CurrentConference::class)->within($other->id, fn () => Period::query()->create([
        'cycle' => 'monthly', 'year' => 2026, 'number' => 9, 'label' => 'September 2026',
        'starts_on' => '2026-09-01', 'ends_on' => '2026-09-30', 'due_on' => '2026-10-05',
    ]));
    $this->postJson('/api/v1/waivers', ['period_id' => $foreign->id] + $body, p8tH($president))->assertNotFound();
    $this->postJson('/api/v1/waivers', ['period_id' => 99999999] + $body, p8tH($president))->assertStatus(422)
        ->assertJsonPath('error.details.0.field', 'period_id');
    expect(PeriodWaiver::withoutGlobalScopes()->where('period_id', $foreign->id)->exists())->toBeFalse();
});

test('a recipient may waive an entry not yet due: can_waive is true on it, the waiver is accepted and the counts move from not_due to waived (L235.5)', function () {
    /** @var TestCase $this */
    p8tLiveAllYear();
    $secretary = $this->makeUser('executive_secretary');
    $kyanja = $this->district('Kyanja');
    $masaka = $this->district('Masaka');
    $form = p8tForm('secretary_stats_q');
    // Q4 2026 is not yet due on 15 November 2026.
    $q4 = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();
    $roster = fn (User $user, string $query = 'unit=received') => $this->getJson('/api/v1/submissions/roster?quarter=2026-Q4&'.$query, p8tH($user))->assertOk()->json();
    $card = fn () => collect(collect($this->getJson('/api/v1/reports/routed', p8tH($secretary))->assertOk()->json('offices'))
        ->firstWhere('unit.key', 'executive_secretary')['cards'])->firstWhere('form.key', 'secretary_stats_q')['counts'];
    $kyanjaCounts = fn (array $r) => collect($r['zones'])->flatMap(fn ($z) => $z['districts'])->firstWhere('id', $kyanja->id)['counts'];

    $before = $roster($secretary);
    $cardBefore = $card();
    expect(p8tEntries($before, 'secretary_stats_q', $kyanja->id)->first())->toMatchArray(['status' => 'not_due', 'waiver' => null, 'can_waive' => true])
        ->and($before['totals']['not_due'])->toBeGreaterThan(0)
        ->and($kyanjaCounts($before)['waived'])->toBe(0);
    // The President receives no secretary_stats_q: no waive right on a not-due entry either (D64).
    expect(p8tEntries($roster($this->makeUser('president'), ''), 'secretary_stats_q', $kyanja->id)->first())
        ->toMatchArray(['status' => 'not_due', 'can_waive' => false]);

    $waiver = $this->postJson('/api/v1/waivers', ['form_id' => $form->id, 'period_id' => $q4->id, 'subject_type' => 'district',
        'subject_id' => $kyanja->id, 'reason' => 'The pastor is on leave next month'], p8tH($secretary))->assertCreated()->json('waiver');

    $after = $roster($secretary);
    $entry = p8tEntries($after, 'secretary_stats_q', $kyanja->id)->first();
    // It keeps its status, carries its waiver, and can_waive is now the right to undo it.
    expect($entry)->toMatchArray(['status' => 'not_due', 'can_waive' => true])
        ->and($entry['waiver'])->toMatchArray(['id' => $waiver['id'], 'reason' => 'The pastor is on leave next month'])
        ->and(p8tEntries($after, 'secretary_stats_q', $masaka->id)->first())->toMatchArray(['status' => 'not_due', 'waiver' => null, 'can_waive' => true])
        ->and($after['totals'])->toMatchArray([
            'expected' => $before['totals']['expected'] - 1, 'not_due' => $before['totals']['not_due'] - 1,
            'waived' => $before['totals']['waived'] + 1, 'not_submitted' => $before['totals']['not_submitted'],
            'sent' => $before['totals']['sent'], 'late' => $before['totals']['late'],
        ])
        ->and($kyanjaCounts($after))->toMatchArray([
            'waived' => 1, 'not_due' => $kyanjaCounts($before)['not_due'] - 1, 'expected' => $kyanjaCounts($before)['expected'] - 1,
        ]);
    // The routed card counts it the same way.
    expect($card())->toMatchArray([
        'expected' => $cardBefore['expected'] - 1, 'not_due' => $cardBefore['not_due'] - 1, 'waived' => $cardBefore['waived'] + 1,
    ]);

    // Undone, it is a plain not-due entry again.
    $this->deleteJson("/api/v1/waivers/{$waiver['id']}", [], p8tH($secretary))->assertOk();
    $undone = $roster($secretary);
    expect(p8tEntries($undone, 'secretary_stats_q', $kyanja->id)->first())->toMatchArray(['status' => 'not_due', 'waiver' => null, 'can_waive' => true])
        ->and($undone['totals'])->toMatchArray(['expected' => $before['totals']['expected'], 'not_due' => $before['totals']['not_due'], 'waived' => $before['totals']['waived']]);
});
