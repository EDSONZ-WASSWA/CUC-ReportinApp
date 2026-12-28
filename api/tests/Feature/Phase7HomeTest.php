<?php

use App\Forms\Definition;
use App\Forms\MetricsFlattener;
use App\Models\District;
use App\Models\Form;
use App\Models\FormHomeStat;
use App\Models\FormVersion;
use App\Models\Metric;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Services\Forms\HomeStats;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Database\Seeders\HomeStatsProposalSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/*
 * Phase 7, L198 and G9: the department Home shows the department's own figures (its forms' status,
 * its Home statistics, its five latest reports), conference figures only from forms it may see, an
 * empty state, "My department" for a dual role; the ratio kind; the seeded Home statistics never
 * overwrite the builder; members' giving never reaches the metrics or the figure sources.
 */

function p7hIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p7hAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p7hDirector(string $unit): User
{
    $user = test()->makeUser('departmental_director');
    test()->postToUnit($user, $unit);

    return $user;
}

function p7hQuarter(): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('starts_on', '<=', now()->toDateString())
        ->orderByDesc('starts_on')->firstOrFail();
}

/** A report of the form for the district (`field@row` => value metrics). */
function p7hReport(string $formKey, Period $period, District $district, array $metrics = [], string $status = 'submitted', ?string $at = null): Submission
{
    return p7hIn(function () use ($formKey, $period, $district, $metrics, $status, $at) {
        $form = Form::query()->where('key', $formKey)->firstOrFail();
        $submission = Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => $period->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => $status, 'is_late' => false, 'submitted_at' => $status === 'draft' ? null : ($at ?? now()),
            'reference_no' => $status === 'draft' ? null : "P7H-{$form->id}-{$period->id}-{$district->id}-".uniqid(),
        ]);
        foreach ($metrics as $key => $value) {
            [$field, $row] = explode('@', $key) + [1 => null];
            Metric::query()->create(['submission_id' => $submission->id, 'form_id' => $form->id, 'period_id' => $period->id,
                'district_id' => $district->id, 'zone_id' => $district->zone_id, 'field_key' => $field, 'row_key' => $row, 'value_num' => $value]);
        }

        return $submission;
    });
}

test('the department Home: its own forms\' status, conference figures only from forms it may see, its latest five reports', function () {
    $youth = p7hDirector('youth_chaplaincy_music');
    $home = $this->getJson('/api/v1/dashboard', p7hAs($youth))->assertOk()->json();

    expect($home['role_view'])->toBe('department')
        ->and($home['empty'])->toBeFalse()
        ->and($home['context']['views'])->toBe(['department'])
        // Youth sees neither the statistics form nor the tithe form: only its reports count.
        ->and(collect($home['kpis'])->pluck('key')->all())->toBe(['reports_submitted'])
        ->and($home)->not->toHaveKey('trend')->not->toHaveKey('membership_trend')
        ->and($home)->not->toHaveKey('tithe_by_zone')->not->toHaveKey('membership_by_zone');
    // Owned (youth_q, youth_m) and received (district_monthly, sections A and F) forms count.
    $forms = collect($home['submission_status']['by_form'])->pluck('form_key');
    expect($forms)->toContain('youth_q')->toContain('district_monthly')->not->toContain('secretary_stats_q');

    // Stewardship receives the tithe form: its tithe card and the tithe by zone come back, membership not.
    $stewardship = $this->getJson('/api/v1/dashboard', p7hAs(p7hDirector('stewardship_development_pgd')))->assertOk()->json();
    expect(collect($stewardship['kpis'])->pluck('key')->all())->toBe(['tithe', 'reports_submitted'])
        ->and($stewardship)->toHaveKey('tithe_by_zone')->not->toHaveKey('membership_by_zone');

    // The five latest sent reports of the own unit (owned, received or ticked), newest first; never a draft or a returned one.
    $q = p7hQuarter();
    $districts = p7hIn(fn () => District::query()->orderBy('name')->take(7)->get());
    foreach ($districts->take(6) as $i => $district) {
        p7hReport('youth_q', $q, $district, at: now()->subHours(10 - $i)->toDateTimeString());
    }
    p7hReport('youth_m', p7hIn(fn () => Period::query()->where('cycle', 'monthly')->where('starts_on', '<=', now()->toDateString())->orderByDesc('starts_on')->first()), $districts[6], status: 'draft');
    p7hReport('secretary_stats_q', $q, $districts[6]); // not Youth's
    $latest = $this->getJson('/api/v1/dashboard', p7hAs($youth))->assertOk()->json('latest');
    expect($latest)->toHaveCount(5)
        ->and(collect($latest)->pluck('form.key')->unique()->all())->toBe(['youth_q'])
        ->and($latest[0]['subject'])->toBe(['type' => 'district', 'id' => $districts[5]->id, 'name' => $districts[5]->name])
        ->and($latest[0]['zone']['id'])->toBe((int) $districts[5]->zone_id)
        ->and($latest[0]['display_status'])->toBe('submitted')
        ->and(array_keys($latest[0]))->toBe(['id', 'reference_no', 'form', 'period', 'subject', 'zone', 'submitted_at', 'display_status']);
});

test('a department that neither owns nor receives a published form sees the empty state (D23, D52, L211.3)', function () {
    $health = p7hDirector('health_ministries');
    $home = $this->getJson('/api/v1/dashboard', p7hAs($health))->assertOk()->json();
    expect($home['role_view'])->toBe('department')->and($home['empty'])->toBeTrue()->and($home['home_stats'] ?? [])->toBe([]);
});

test('a director who is also a pastor chooses My department with scope=department', function () {
    $user = $this->makeUser('district_pastor', $this->district('Makerere'));
    $this->postToUnit($user, 'youth_chaplaincy_music');
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($this->cuc()->id);
    $user->assignRole('departmental_director');
    $registrar->setPermissionsTeamId(null);

    $default = $this->getJson('/api/v1/dashboard', p7hAs($user))->assertOk()->json();
    expect($default['role_view'])->toBe('district')->and($default['context']['views'])->toBe(['district', 'department']);
    $department = $this->getJson('/api/v1/dashboard?scope=department', p7hAs($user))->assertOk()->json();
    expect($department['role_view'])->toBe('department')->and($department)->toHaveKey('latest');
    $this->getJson('/api/v1/dashboard?scope=other', p7hAs($user))->assertUnprocessable();
    // A pastor with no unit cannot take the department view: the default answers.
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    expect($this->getJson('/api/v1/dashboard?scope=department', p7hAs($pastor))->assertOk()->json('role_view'))->toBe('district');
});

test('the ratio kind: numerator and denominator summed over the period, shown as a percentage', function () {
    $admin = $this->makeUser('it_admin');
    $stats = ['stats' => [
        ['field_key' => 'a_persons.adventurers.invested', 'denominator_key' => 'a_membership.adventurer.total', 'kind' => 'ratio', 'total' => 'sum', 'label' => ['en' => 'Adventurer rate']],
        ['field_key' => 'a_persons.invested', 'denominator_key' => 'a_membership.total', 'kind' => 'ratio', 'total' => 'sum', 'label' => ['en' => 'All clubs']],
    ]];
    $saved = $this->putJson('/api/v1/design/forms/youth_q/home-stats', $stats, p7hAs($admin))->assertOk()->json('stats');
    expect($saved[0])->toMatchArray(['field_key' => 'a_persons.adventurers.invested', 'denominator_key' => 'a_membership.adventurer.total', 'kind' => 'ratio']);
    // The checks (the shared vectors cover each code).
    $this->putJson('/api/v1/design/forms/youth_q/home-stats', ['stats' => [['field_key' => 'a_persons.adventurers.invested', 'kind' => 'kpi', 'total' => 'sum', 'label' => ['en' => 'x']]]], p7hAs($admin))
        ->assertStatus(422)->assertJsonPath('error.code', 'unknown_field');
    $this->putJson('/api/v1/design/forms/youth_q/home-stats', ['stats' => [['field_key' => 'a.a1', 'kind' => 'ratio', 'total' => 'sum', 'label' => ['en' => 'x']]]], p7hAs($admin))
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    $q = p7hQuarter();
    $previous = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('starts_on', '<', $q->starts_on->toDateString())->orderByDesc('starts_on')->firstOrFail();
    [$d1, $d2, $d3] = p7hIn(fn () => District::query()->orderBy('name')->take(3)->get()->all());
    p7hReport('youth_q', $q, $d1, ['a_persons.invested@adventurers' => 3, 'a_membership.total@adventurer' => 10, 'a_persons.invested@_totals' => 5, 'a_membership.total@_totals' => 40]);
    p7hReport('youth_q', $q, $d2, ['a_persons.invested@adventurers' => 4, 'a_membership.total@adventurer' => 18, 'a_persons.invested@_totals' => 4, 'a_membership.total@_totals' => 20]);
    // A returned report is not a sent one: it counts in neither part.
    p7hReport('youth_q', $q, $d3, ['a_persons.invested@adventurers' => 50, 'a_membership.total@adventurer' => 50], 'returned');
    p7hReport('youth_q', $previous, $d1, ['a_persons.invested@adventurers' => 1, 'a_membership.total@adventurer' => 4]);

    $cards = collect($this->getJson('/api/v1/dashboard', p7hAs(p7hDirector('youth_chaplaincy_music')))->assertOk()->json('home_stats'))->keyBy('label');
    expect($cards['Adventurer rate'])->toMatchArray([
        'kind' => 'ratio', 'field_key' => 'a_persons.adventurers.invested', 'denominator_key' => 'a_membership.adventurer.total',
        'value' => 25.0, 'previous' => 25.0, 'unit' => '%', 'numerator' => 7.0, 'denominator' => 28.0,
        'previous_numerator' => 1.0, 'previous_denominator' => 4.0, 'period' => ['id' => $q->id, 'label' => $q->label],
    ])->and($cards['All clubs']['value'])->toEqual(15.0); // JSON sends a whole percentage as 15
});

test('the proposal is seeded once per form and never overwrites the builder', function () {
    $youth = p7hIn(fn () => Form::query()->where('key', 'youth_q')->firstOrFail());
    $seeded = p7hIn(fn () => FormHomeStat::query()->where('form_id', $youth->id)->orderBy('sort')->get());
    expect($seeded->pluck('kind')->countBy()->all())->toMatchArray(['ratio' => 4])
        ->and($seeded->firstWhere('field_key', 'a_persons.mg_syl.invested')->denominator_key)->toBe('a.a2')
        ->and(p7hIn(fn () => FormHomeStat::query()->count()))->toBeGreaterThan(30);

    // Run again: nothing changes.
    $before = p7hIn(fn () => FormHomeStat::query()->withTrashed()->orderBy('id')->get(['id', 'form_id', 'field_key', 'kind', 'deleted_at'])->toArray());
    p7hIn(fn () => (new HomeStatsProposalSeeder)->run());
    expect(p7hIn(fn () => FormHomeStat::query()->withTrashed()->orderBy('id')->get(['id', 'form_id', 'field_key', 'kind', 'deleted_at'])->toArray()))->toBe($before);

    // A builder change stays: a replaced list, and a list emptied in the builder.
    $admin = $this->makeUser('it_admin');
    $this->putJson('/api/v1/design/forms/youth_q/home-stats', ['stats' => [['field_key' => 'a.a1', 'kind' => 'kpi', 'total' => 'sum', 'label' => ['en' => 'Clubs only']]]], p7hAs($admin))->assertOk();
    $this->putJson('/api/v1/design/forms/youth_m/home-stats', ['stats' => []], p7hAs($admin))->assertOk();
    p7hIn(fn () => (new HomeStatsProposalSeeder)->run());
    expect(p7hIn(fn () => FormHomeStat::query()->where('form_id', $youth->id)->pluck('field_key')->all()))->toBe(['a.a1'])
        ->and(p7hIn(fn () => FormHomeStat::query()->whereHas('form', fn ($f) => $f->where('key', 'youth_m'))->count()))->toBe(0);
    // A form that never had any gets them.
    p7hIn(fn () => FormHomeStat::query()->withTrashed()->whereHas('form', fn ($f) => $f->where('key', 'land_q'))->forceDelete());
    $land = p7hIn(fn () => Form::query()->where('key', 'land_q')->firstOrFail());
    expect(p7hIn(fn () => HomeStatsProposalSeeder::seedForm($land)))->toBe(3);
});

test('G9: giving sections never reach the metrics, the figure sources, or the metrics already stored', function () {
    $definition = ['schema_version' => 2, 'key' => 'x', 'title' => ['en' => 'X'], 'cycle' => 'quarterly', 'subject_level' => 'district', 'sections' => [
        ['key' => 'a', 'title' => ['en' => 'A'], 'layout' => 'fields', 'fields' => [['key' => 'a1', 'type' => 'integer', 'label' => ['en' => 'A1']]]],
        ['key' => 'gv', 'title' => ['en' => 'GV'], 'layout' => 'fields', 'personal_data' => 'giving', 'fields' => [['key' => 'gv1', 'type' => 'currency', 'label' => ['en' => 'G']]]],
        ['key' => 'blk', 'title' => ['en' => 'B'], 'layout' => 'blocks', 'block_sections' => [
            ['key' => 'inner', 'title' => ['en' => 'I'], 'layout' => 'fields', 'fields' => [['key' => 'i1', 'type' => 'integer', 'label' => ['en' => 'I1']]]],
            ['key' => 'igv', 'title' => ['en' => 'IG'], 'layout' => 'fields', 'personal_data' => 'giving', 'fields' => [['key' => 'g1', 'type' => 'currency', 'label' => ['en' => 'G1']]]],
        ]],
    ]];
    $metrics = MetricsFlattener::flatten(new Definition($definition), ['a' => ['a1' => 3], 'gv' => ['gv1' => 500],
        'blk' => ['_district' => ['inner' => ['i1' => 2], 'igv' => ['g1' => 900]]]]);
    expect(collect($metrics)->pluck('field_key')->all())->toBe(['a.a1', 'inner.i1']);

    // The figure sources: a giving field is never offered nor accepted.
    $admin = $this->makeUser('it_admin');
    $form = p7hIn(fn () => Form::query()->with('currentVersion')->where('key', 'sabbath_school_q')->firstOrFail());
    $withGiving = $form->currentVersion->definition;
    $withGiving['sections'][] = ['key' => 'gv', 'title' => ['en' => 'GIVING'], 'layout' => 'fields', 'personal_data' => 'giving',
        'fields' => [['key' => 'gv_amount', 'type' => 'currency', 'label' => ['en' => 'Gift']]]];
    p7hIn(function () use ($form, $withGiving) {
        $version = FormVersion::query()->create(['form_id' => $form->id, 'version' => 99, 'definition' => $withGiving,
            'checksum' => hash('sha256', json_encode($withGiving)), 'cycle' => 'quarterly', 'subject_level' => 'district',
            'state' => 'published', 'published_at' => now()->subDays(2)]);
        $form->update(['current_version_id' => $version->id]);
    });
    Settings::instance()->forget();
    $fields = collect($this->getJson('/api/v1/admin/settings', p7hAs($admin))->assertOk()->json('groups'))
        ->flatMap(fn ($g) => $g['items'] ?? [])->firstWhere('key', 'dashboard.figures')['options']['fields'];
    expect(collect($fields)->where('form_key', 'sabbath_school_q')->pluck('field_key'))->not->toContain('gv.gv_amount');
    $this->putJson('/api/v1/admin/settings', ['values' => ['dashboard.figures' => ['tithe_received' => ['form_key' => 'sabbath_school_q', 'field_key' => 'gv.gv_amount']]]], p7hAs($admin))
        ->assertStatus(422);
    // The exports.assembled_forms setting left the registry (L197).
    $this->putJson('/api/v1/admin/settings', ['values' => ['exports.assembled_forms' => []]], p7hAs($admin))->assertStatus(422);

    // The data step soft-deletes the giving metrics already stored, and only those.
    $report = p7hReport('sabbath_school_q', p7hQuarter(), $this->district('Makerere'), ['gv.gv_amount' => 777, 'a.a1' => 4]);
    (require base_path('database/migrations/2026_12_27_700001_soft_delete_giving_metrics.php'))->up();
    $left = p7hIn(fn () => Metric::query()->where('submission_id', $report->id)->pluck('field_key')->all());
    expect($left)->toBe(['a.a1'])
        ->and(DB::table('metrics')->where('submission_id', $report->id)->whereNotNull('deleted_at')->pluck('field_key')->all())->toBe(['gv.gv_amount']);
});

test('the shared vectors hold for HomeStats::problem (sanity: one case through the endpoint)', function () {
    $fields = HomeStats::fieldsFrom([p7hIn(fn () => Form::query()->where('key', 'youth_q')->firstOrFail()->currentVersion->definition)]);
    expect(HomeStats::problem($fields, [['field_key' => 'a_persons.mg_syl.invested', 'denominator_key' => 'a.a2', 'kind' => 'ratio', 'total' => 'sum', 'label' => ['en' => 'MG']]]))->toBeNull();
});

test('L204: /me carries the views, the same list as the dashboard\'s context.views, at a fixed cost', function () {
    $dual = $this->makeUser('district_pastor', $this->district('Makerere'));
    $this->postToUnit($dual, 'youth_chaplaincy_music');
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($this->cuc()->id);
    $dual->assignRole('departmental_director');
    $registrar->setPermissionsTeamId(null);
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $officer = $this->makeUser('president');

    $expected = ['dual' => ['district', 'department'], 'pastor' => ['district'], 'officer' => ['conference']];
    foreach (['dual' => $dual, 'pastor' => $pastor, 'officer' => $officer] as $who => $user) {
        $me = $this->getJson('/api/v1/me', p7hAs($user))->assertOk()->json('user.views');
        $context = $this->getJson('/api/v1/dashboard', p7hAs($user))->assertOk()->json('context.views');
        expect($me)->toBe($context, "{$who}: /me.views is context.views")->and($me)->toBe($expected[$who]);
    }

    // More postings, the same number of queries: the views read the postings once.
    $count = function (User $user) {
        $headers = p7hAs($user);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/me', $headers)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count($dual);
    $before = $count($dual);
    $this->postToUnit($dual, 'women_children');
    $this->postToUnit($dual, 'communication_asi');
    expect($count($dual))->toBe($before)
        ->and($this->getJson('/api/v1/me', p7hAs($dual))->json('user.views'))->toBe(['district', 'department']);
});
