<?php

use App\Models\District;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;

/*
 * Phase 7, L199 and the gap fixes: viewers never see drafts; `unit=mine` and `quarter=`; the roster
 * across a department's forms; zone nodes carry their type; the grouped list says when it is cut
 * (G8); the roster's districts say whether the church figures may be shown (G7); each church
 * figure needs its own form (G10); a version with no `applies_from` has always applied (L201).
 */

function p7rIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p7rAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p7rDirector(string $unit): User
{
    $user = test()->makeUser('departmental_director');
    test()->postToUnit($user, $unit);

    return $user;
}

function p7rPeriod(string $cycle, int $year, int $number): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', $cycle)->where('year', $year)->where('number', $number)->firstOrFail();
}

function p7rReport(string $formKey, Period $period, District $district, string $status = 'submitted', bool $late = false): Submission
{
    return p7rIn(function () use ($formKey, $period, $district, $status, $late) {
        $form = Form::query()->where('key', $formKey)->firstOrFail();

        return Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => $period->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => $status, 'is_late' => $late, 'submitted_at' => $status === 'draft' ? null : now(),
            'answers' => ['a' => ['a1' => 3]],
            'reference_no' => $status === 'draft' ? null : "P7R-{$form->id}-{$period->id}-{$district->id}",
        ]);
    });
}

beforeEach(function () {
    $this->makerere = $this->district('Makerere');
    $this->zone = p7rIn(fn () => Zone::query()->findOrFail($this->makerere->zone_id));
    $this->q3 = p7rPeriod('quarterly', 2026, 3);
});

test('viewers never see drafts; the fillers keep theirs; a returned report stays visible', function () {
    $draft = p7rReport('youth_q', $this->q3, $this->makerere, 'draft');
    $other = p7rIn(fn () => District::query()->where('zone_id', $this->zone->id)->where('id', '!=', $this->makerere->id)->firstOrFail());
    $returned = p7rReport('youth_q', $this->q3, $other, 'returned');

    $pastor = $this->makeUser('district_pastor', $this->makerere);
    $associate = $this->makeUser('associate_pastor', $this->makerere, 'associate_pastor');
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $this->zone->id);
    $viewers = [$leader, p7rDirector('youth_chaplaincy_music'), $this->makeUser('president')];

    foreach ([$pastor, $associate] as $filler) {
        $this->getJson("/api/v1/submissions/{$draft->id}", p7rAs($filler))->assertOk();
        expect(collect($this->getJson('/api/v1/submissions?form=youth_q', p7rAs($filler))->assertOk()->json('data'))->pluck('id'))->toContain($draft->id);
    }
    foreach ($viewers as $viewer) {
        $ids = collect($this->getJson('/api/v1/submissions?form=youth_q', p7rAs($viewer))->assertOk()->json('data'))->pluck('id');
        expect($ids)->not->toContain($draft->id)->toContain($returned->id);
        $this->getJson("/api/v1/submissions/{$draft->id}", p7rAs($viewer))->assertForbidden();
        $this->getJson("/api/v1/submissions/{$draft->id}/paper", p7rAs($viewer))->assertForbidden();
        $this->get("/api/v1/submissions/{$draft->id}/pdf", p7rAs($viewer))->assertForbidden();
        $this->getJson("/api/v1/submissions/{$returned->id}", p7rAs($viewer))->assertOk();
        $grouped = json_encode($this->getJson('/api/v1/submissions?grouped=1&form=youth_q', p7rAs($viewer))->assertOk()->json('groups'));
        expect($grouped)->not->toContain('"id":'.$draft->id.',');
        // The one-form roster shows no draft either: the district is not sent (missing past due).
        $roster = collect($this->getJson("/api/v1/submissions?grouped=1&form=youth_q&period={$this->q3->id}", p7rAs($viewer))->assertOk()->json('groups'))
            ->flatMap(fn ($z) => $z['children'])->firstWhere('key', 'district:'.$this->makerere->id);
        expect($roster['status'])->toBe('missing')->and($roster['submission_id'])->toBeNull();
    }
});

test('unit=mine, quarter=, zone node types and the cut of the grouped list', function () {
    $youth = p7rDirector('youth_chaplaincy_music');
    $july = p7rPeriod('monthly', 2026, 7);
    $october = p7rPeriod('monthly', 2026, 10);
    $a = p7rReport('youth_q', $this->q3, $this->makerere);
    $b = p7rReport('youth_m', $july, $this->makerere);
    $c = p7rReport('youth_m', $october, $this->makerere);
    $d = p7rReport('district_monthly', $july, $this->makerere); // received (sections A and F)
    $e = p7rReport('sabbath_school_q', $this->q3, $this->makerere); // not Youth's

    $president = $this->makeUser('president');
    $mine = fn (User $u, string $q = '') => collect($this->getJson('/api/v1/submissions?unit=mine'.$q, p7rAs($u))->assertOk()->json('data'))->pluck('id');
    expect($mine($youth)->all())->toEqualCanonicalizing([$a->id, $b->id, $c->id, $d->id])
        ->and($mine($youth, '&department=youth_chaplaincy_music')->all())->toEqualCanonicalizing([$a->id, $b->id, $c->id])
        ->and($mine($youth, '&quarter=2026-Q3')->all())->toEqualCanonicalizing([$a->id, $b->id, $d->id])
        ->and($mine($this->makeUser('district_pastor', $this->makerere)))->toBeEmpty()
        // The president's office owns district_monthly: their own unit's forms.
        ->and($mine($president)->all())->toContain($d->id)->not->toContain($e->id);
    $this->getJson('/api/v1/submissions?unit=all', p7rAs($youth))->assertUnprocessable();
    $this->getJson('/api/v1/submissions?quarter=2026-Q5', p7rAs($youth))->assertUnprocessable();
    $this->getJson('/api/v1/submissions?quarter=2026-Q3&month=2026-07', p7rAs($youth))->assertUnprocessable();
    // `year` with a quarter: the quarter carries its year; meta.months leaves the quarter out.
    $meta = $this->getJson('/api/v1/submissions?unit=mine&year=2026&quarter=2026-Q3', p7rAs($youth))->assertOk()->json('meta.months');
    expect($meta['10'])->toBe(1)->and($meta['9'])->toBe(1);
    $this->get('/api/v1/submissions/export.xlsx?unit=mine&quarter=2026-Q3', p7rAs($youth))->assertOk();

    $grouped = $this->getJson('/api/v1/submissions?grouped=1&unit=mine', p7rAs($youth))->assertOk()->json();
    expect($grouped['meta'])->toBe(['truncated' => false, 'limit' => 5000])
        ->and(collect($grouped['groups'])->firstWhere('key', 'zone:'.$this->zone->id)['type'])->toBe($this->zone->type);
    $roster = $this->getJson("/api/v1/submissions?grouped=1&form=youth_q&period={$this->q3->id}", p7rAs($youth))->assertOk()->json();
    expect($roster['meta']['truncated'])->toBeFalse()
        ->and($roster['groups'][0])->toHaveKey('type');
});

test('the roster across forms: zone or station, district, each form of the window with its status', function () {
    $youth = p7rDirector('youth_chaplaincy_music');
    $other = p7rIn(fn () => District::query()->where('zone_id', $this->zone->id)->where('id', '!=', $this->makerere->id)->orderBy('name')->firstOrFail());
    $sent = p7rReport('youth_q', $this->q3, $this->makerere, late: true);
    p7rReport('youth_m', p7rPeriod('monthly', 2026, 8), $this->makerere);
    $returned = p7rReport('youth_q', $this->q3, $other, 'returned');
    p7rReport('youth_m', p7rPeriod('monthly', 2026, 9), $other, 'draft');

    $json = $this->getJson('/api/v1/submissions/roster?unit=mine&quarter=2026-Q3', p7rAs($youth))->assertOk()->json();
    expect($json['window'])->toBe(['kind' => 'quarter', 'from' => '2026-07-01', 'to' => '2026-09-30', 'label' => '2026-Q3'])
        ->and(collect($json['forms'])->pluck('key')->all())->toContain('youth_q')->toContain('youth_m')->toContain('district_monthly');
    $zone = collect($json['zones'])->firstWhere('id', $this->zone->id);
    expect($zone['type'])->toBe($this->zone->type);
    $mk = collect($zone['districts'])->firstWhere('id', $this->makerere->id);
    $entries = collect($mk['forms'])->groupBy('form.key');
    expect($entries['youth_q'])->toHaveCount(1)
        ->and($entries['youth_q'][0])->toMatchArray(['status' => 'late', 'returned' => false, 'submission_id' => $sent->id])
        ->and($entries['youth_q'][0]['period'])->toMatchArray(['id' => $this->q3->id, 'ends_on' => '2026-09-30'])
        ->and($entries['youth_m']->pluck('status', 'period.label')->all())->toMatchArray(['July 2026' => 'not_submitted', 'August 2026' => 'sent', 'September 2026' => 'not_submitted'])
        ->and($mk['counts']['expected'])->toBe($mk['counts']['sent'] + $mk['counts']['late'] + $mk['counts']['not_submitted'] + $mk['counts']['not_due']);
    $od = collect(collect($zone['districts'])->firstWhere('id', $other->id)['forms'])->groupBy('form.key');
    // A returned report is not sent; a draft is never a report for a viewer.
    expect($od['youth_q'][0])->toMatchArray(['status' => 'not_submitted', 'returned' => true, 'submission_id' => $returned->id])
        ->and($od['youth_m']->firstWhere('period.label', 'September 2026')['submission_id'])->toBeNull();

    // The status filter, a month, the zone filter, and the required unit or department.
    $late = $this->getJson('/api/v1/submissions/roster?unit=mine&quarter=2026-Q3&status=late', p7rAs($youth))->assertOk()->json('zones');
    expect(collect($late)->flatMap(fn ($z) => $z['districts'])->flatMap(fn ($d) => $d['forms'])->pluck('status')->unique()->all())->toBe(['late']);
    $september = $this->getJson('/api/v1/submissions/roster?department=youth_chaplaincy_music&month=2026-09', p7rAs($youth))->assertOk()->json();
    $labels = collect($september['zones'])->flatMap(fn ($z) => $z['districts'])->flatMap(fn ($d) => $d['forms'])->pluck('period.label')->unique()->sort()->values()->all();
    expect($labels)->toBe(['Q3 2026', 'September 2026']);
    $only = $this->getJson("/api/v1/submissions/roster?unit=mine&quarter=2026-Q3&zone={$this->zone->id}", p7rAs($youth))->assertOk()->json('zones');
    expect(collect($only)->pluck('id')->all())->toBe([$this->zone->id]);
    $this->getJson('/api/v1/submissions/roster?quarter=2026-Q3', p7rAs($youth))->assertUnprocessable();
    $this->getJson('/api/v1/submissions/roster?unit=mine&month=2026-09&quarter=2026-Q3', p7rAs($youth))->assertUnprocessable();
    $this->getJson('/api/v1/submissions/roster?unit=mine&zone=99999999', p7rAs($youth))->assertNotFound();

    // A zone leader sees their own zone only.
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $this->zone->id);
    $theirs = $this->getJson('/api/v1/submissions/roster?department=youth_chaplaincy_music&quarter=2026-Q3', p7rAs($leader))->assertOk()->json('zones');
    expect(collect($theirs)->pluck('id')->all())->toBe([$this->zone->id]);
});

test('G7 and G10: the church figures need each figure\'s form', function () {
    $q = $this->q3;
    $youth = p7rDirector('youth_chaplaincy_music');
    $stewardship = p7rDirector('stewardship_development_pgd');
    $president = $this->makeUser('president');

    $node = fn (User $u, string $form) => collect($this->getJson("/api/v1/submissions?grouped=1&form={$form}&period={$q->id}", p7rAs($u))->assertOk()->json('groups'))
        ->flatMap(fn ($z) => $z['children'])->firstWhere('key', 'district:'.$this->makerere->id);
    expect($node($youth, 'youth_q')['can'])->toBe(['church_figures' => false])
        ->and($node($stewardship, 'church_tithe_q')['can'])->toBe(['church_figures' => true])
        ->and($node($president, 'youth_q')['can'])->toBe(['church_figures' => true]);

    $url = "/api/v1/reports/church-figures?district_id={$this->makerere->id}&period_id={$q->id}";
    $this->getJson($url, p7rAs($youth))->assertForbidden();
    $mine = $this->getJson($url, p7rAs($stewardship))->assertOk()->json();
    expect($mine['hidden'])->toBe(['members', 'baptisms', 'seventh_sabbath'])
        ->and($mine['totals']['members'])->toBeNull()
        ->and($mine['totals'])->toHaveKey('tithe_received')
        ->and(collect($mine['data'])->every(fn ($r) => $r['members'] === null && array_key_exists('tithe_received', $r)))->toBeTrue();
    expect($this->getJson($url, p7rAs($president))->assertOk()->json('hidden'))->toBe([]);
});

test('L201: a version with no applies_from has always applied, so earlier unsent periods since the posting started are listed', function () {
    $this->onDate('2026-11-15 10:00:00');
    $pastor = $this->makeUser('district_pastor');
    p7rIn(fn () => Posting::query()->create(['user_id' => $pastor->id, 'post_type' => Posting::TYPE_DISTRICT, 'district_id' => $this->makerere->id,
        'position' => 'district_pastor', 'status' => 'active', 'starts_on' => '2026-04-15']));
    // Every youth_q version was published yesterday, none with a start date (the seed's version 1).
    p7rIn(fn () => FormVersion::query()->whereHas('form', fn ($f) => $f->where('key', 'youth_q'))->update(['published_at' => now()->subDay(), 'applies_from' => null]));
    // youth_m's versions carry a start date: that bound stays.
    p7rIn(fn () => FormVersion::query()->whereHas('form', fn ($f) => $f->where('key', 'youth_m'))->update(['published_at' => now()->subDay(), 'applies_from' => '2026-10-01']));

    $items = collect($this->getJson('/api/v1/my/forms', p7rAs($pastor))->assertOk()->json('data'));
    $quarters = $items->where('form.key', 'youth_q')->pluck('period.label')->all();
    $months = $items->where('form.key', 'youth_m')->pluck('period.label')->all();
    expect($quarters)->toContain('Q2 2026')->toContain('Q3 2026')->toContain('Q4 2026')->not->toContain('Q1 2026')
        ->and($months)->toContain('October 2026')->not->toContain('September 2026');
});
