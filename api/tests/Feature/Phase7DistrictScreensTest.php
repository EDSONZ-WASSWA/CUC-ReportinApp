<?php

use App\Models\Church;
use App\Models\Delegation;
use App\Models\District;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/*
 * L202: a viewer never sees a draft on the district screens. To a caller who may not fill the
 * report, a period whose report is a draft looks exactly like a period with no report on the
 * district list, the overview, the quarter tab, the Churches tab and a church's row: status
 * `not_started`, counted as missing, no submission id, raw status, values or row status. The
 * district's pastors and a fill delegate keep `draft`, `due_soon` and `overdue`; sent and returned
 * reports show the same to everyone.
 */

// The monthly church grid (church_monthly is monthly until 2026) and Q4 2026.
beforeEach(function () {
    $this->onDate(TestCase::BEFORE_2027);
    $this->district = $this->district('Makerere');
    $this->church = app(CurrentConference::class)->within($this->cuc()->id, fn () => Church::query()->create([
        'district_id' => $this->district->id, 'name' => 'P7 Screens Church', 'type' => 'organised',
    ]));
    $this->pastor = $this->makeUser('district_pastor', $this->district);
    $this->officer = $this->makeUser('president');
    $this->director = $this->makeUser('departmental_director');
    $this->postToUnit($this->director, 'youth_chaplaincy_music');
    $this->month = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('year', 2026)->where('number', 11)->firstOrFail();
    $this->quarter = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();
});

function p7dH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** The pastor's drafts: the month's church grid (one church row filled) and the quarter's youth report. */
function p7dDrafts(): array
{
    $t = test();
    $t->patchJson("/api/v1/districts/{$t->district->id}/churches/{$t->church->id}/monthly", [
        'month' => '2026-11', 'values' => ['memberships' => 123, 'tithe_ytd' => 456, 'baptisms_ytd' => 7],
    ], p7dH($t->pastor))->assertOk();
    $grid = Submission::withoutGlobalScope('conference')->where('district_id', $t->district->id)->where('period_id', $t->month->id)->firstOrFail();
    $youthId = $t->postJson("/api/v1/forms/youth_q/periods/{$t->quarter->id}/draft", [], p7dH($t->pastor))->assertOk()->json('submission.id');
    $youth = Submission::withoutGlobalScope('conference')->findOrFail($youthId);
    expect($grid->status)->toBe('draft')->and($youth->status)->toBe('draft');

    return [$grid, $youth];
}

/** What a caller sees of the district on the three routes (and the Churches tab and the church row). */
function p7dScreens(User $user): array
{
    $t = test();
    $d = $t->district->id;
    $list = collect($t->getJson('/api/v1/reports/districts?month=2026-11', p7dH($user))->assertOk()->json('districts'))->firstWhere('district_id', $d);
    $overview = $t->getJson("/api/v1/districts/{$d}/overview?month=2026-11", p7dH($user))->assertOk()->json();
    $quarter = $t->getJson("/api/v1/districts/{$d}/quarter?year=2026&quarter=4", p7dH($user))->assertOk()->json();
    $grid = $t->getJson("/api/v1/districts/{$d}/church-grid?month=2026-11", p7dH($user))->assertOk()->json();
    $row = $t->getJson("/api/v1/districts/{$d}/churches/{$t->church->id}/monthly?month=2026-11", p7dH($user));

    return [
        'list' => $list,
        'overview' => $overview,
        'month_chip' => collect($overview['months'])->firstWhere('month', 11),
        'youth' => collect($quarter['forms'])->firstWhere('form.key', 'youth_q'),
        'grid' => $grid,
        'church' => collect($grid['churches'])->firstWhere('church_id', $t->church->id),
        'row' => $row,
    ];
}

test('an officer sees a pastor\'s draft as no report on the list, the overview, the quarter tab, the Churches tab and the row', function () {
    [, $youth] = p7dDrafts();
    $seen = p7dScreens($this->officer);

    expect($seen['list'])->toMatchArray(['status' => 'not_started', 'is_late' => false, 'submitted_at' => null])
        ->and($seen['overview']['submission'])->toBeNull()
        ->and($seen['overview']['filled_churches'])->toBe(0)
        ->and($seen['month_chip'])->toMatchArray(['status' => 'not_started', 'submitted_at' => null])
        ->and($seen['youth'])->toMatchArray(['submission_id' => null, 'display_status' => 'not_started'])
        ->and((float) $seen['youth']['completeness_pct'])->toBe(0.0)
        ->and($seen['grid']['submission'])->toBeNull()
        ->and($seen['church'])->toMatchArray(['members' => null, 'tithe_ytd' => null, 'baptisms_ytd' => null, 'status' => 'not_started'])
        ->and($seen['grid']['totals']['filled_count'])->toBe(0);
    // A church's row opens no draft for a non-filler: as with no report at all.
    $seen['row']->assertForbidden();
    // Counted as missing in the list's summary.
    $summary = $this->getJson('/api/v1/reports/districts?month=2026-11', p7dH($this->officer))->json('summary');
    expect($summary['missing'])->toBe($summary['total'] - $summary['submitted']);
    // No id, raw status or answers version leaks anywhere in the answers.
    $text = json_encode([$seen['list'], $seen['overview'], $seen['youth'], $seen['grid']]);
    expect($text)->not->toContain('"draft"')->not->toContain('answers_version')->not->toContain('"submission_id":'.$youth->id);
});

test('a director sees the youth draft as not started on the quarter tab', function () {
    [, $youth] = p7dDrafts();
    $quarter = $this->getJson("/api/v1/districts/{$this->district->id}/quarter?year=2026&quarter=4", p7dH($this->director))->assertOk()->json();
    expect(collect($quarter['forms'])->firstWhere('form.key', 'youth_q'))->toMatchArray(['submission_id' => null, 'display_status' => 'not_started']);
    // The church grid's form is not the director's: the list and the overview stay closed to them.
    $this->getJson('/api/v1/reports/districts?month=2026-11', p7dH($this->director))->assertForbidden();
    $this->getJson("/api/v1/districts/{$this->district->id}/overview?month=2026-11", p7dH($this->director))->assertForbidden();
});

test('the pastor and a fill delegate keep the draft on every screen', function () {
    [$grid, $youth] = p7dDrafts();
    $delegate = $this->makeUser('district_pastor', $this->district('Masaka'));
    app(CurrentConference::class)->within($this->cuc()->id, fn () => Delegation::query()->create([
        'user_id' => $delegate->id, 'form_id' => null, 'scope_type' => 'district', 'scope_id' => $this->district->id, 'granted_by' => $this->officer->id, 'confirmation' => 'confirmed',
    ]));
    $drafting = ['draft', 'due_soon', 'overdue'];

    foreach ([$this->pastor, $delegate] as $filler) {
        $seen = p7dScreens($filler);
        expect($seen['overview']['submission']['id'])->toBe($grid->id)
            ->and($seen['overview']['submission']['status'])->toBe('draft')
            ->and($seen['overview']['submission']['display_status'])->toBeIn($drafting)
            ->and($seen['month_chip']['status'])->toBeIn($drafting)
            ->and($seen['youth']['submission_id'])->toBe($youth->id)
            ->and($seen['youth']['display_status'])->toBeIn($drafting)
            ->and($seen['grid']['submission']['id'])->toBe($grid->id)
            ->and($seen['church'])->toMatchArray(['members' => 123, 'tithe_ytd' => 456, 'baptisms_ytd' => 7]);
        $seen['row']->assertOk()->assertJsonPath('submission.id', $grid->id)->assertJsonPath('submission.status', 'draft');
    }
    // The flat list is for several-zone viewers; the delegate reaches it through the delegation.
    expect(p7dScreens($delegate)['list']['status'])->toBeIn($drafting);
});

test('a sent or returned report shows the same to the pastor, the officer and the director', function () {
    [$grid, $youth] = p7dDrafts();
    app(CurrentConference::class)->within($this->cuc()->id, function () use ($grid, $youth) {
        foreach ([$grid, $youth] as $report) {
            $report->forceFill(['status' => 'submitted', 'submitted_at' => now(), 'is_late' => false, 'reference_no' => 'P7D-'.$report->id])->save();
        }
    });

    $pastor = p7dScreens($this->pastor);
    $officer = p7dScreens($this->officer);
    foreach ([$pastor, $officer] as $seen) {
        expect($seen['overview']['submission'])->toMatchArray(['id' => $grid->id, 'status' => 'submitted', 'display_status' => 'submitted'])
            ->and($seen['month_chip']['status'])->toBe('submitted')
            ->and($seen['youth'])->toMatchArray(['submission_id' => $youth->id, 'display_status' => 'submitted'])
            ->and($seen['grid']['submission']['id'])->toBe($grid->id)
            ->and($seen['church']['members'])->toEqual(123);
    }
    expect($officer['list']['status'])->toBe('submitted')
        ->and($officer['overview']['months'])->toBe($pastor['overview']['months'])
        ->and($officer['youth'])->toBe($pastor['youth'])
        ->and($officer['grid']['churches'])->toBe($pastor['grid']['churches']);

    app(CurrentConference::class)->within($this->cuc()->id, fn () => $youth->forceFill(['status' => 'returned'])->save());
    foreach ([$this->pastor, $this->officer, $this->director] as $user) {
        $quarter = $this->getJson("/api/v1/districts/{$this->district->id}/quarter?year=2026&quarter=4", p7dH($user))->assertOk()->json();
        expect(collect($quarter['forms'])->firstWhere('form.key', 'youth_q'))->toMatchArray(['submission_id' => $youth->id, 'display_status' => 'returned']);
    }
});
