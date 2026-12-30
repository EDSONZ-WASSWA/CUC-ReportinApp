<?php

use App\Forms\Calculator;
use App\Forms\Definition;
use App\Models\Church;
use App\Models\DraftFieldEdit;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Giver;
use App\Models\Period;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\User;
use App\Services\Forms\FormImpact;
use App\Services\Forms\VersionMove;
use App\Services\Structure\StructureTimeline;
use App\Services\SubmissionService;
use App\Support\Access;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Database\Seeders\ProposedFormsSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/*
 * Phase 11, the Lead's decisions L322: "Total No. of Participants" counts the named givers once
 * each, and a treasury report of an audited period says so on its list row and its payload.
 */

function p322H(User $user): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();

    return test()->tokenHeaders($user);
}

function p322In(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

/** A church in Makerere with its treasurer and the published proposal. */
function p322Setup(string $name): array
{
    $district = test()->district('Makerere');
    $church = p322In(fn () => Church::query()->create(['district_id' => $district->id, 'name' => $name, 'type' => 'organised']));
    StructureTimeline::forget();
    $treasurer = test()->makeUser(Access::CHURCH_TREASURER);
    p322In(fn () => Posting::query()->create([
        'user_id' => $treasurer->id, 'post_type' => Posting::TYPE_CHURCH, 'position' => Posting::CHURCH_TREASURER,
        'district_id' => $district->id, 'church_id' => $church->id, 'status' => 'active', 'starts_on' => '2026-01-01',
    ]));
    p322In(fn () => (new ProposedFormsSeeder)->run());
    $form = p322In(fn () => Form::query()->where('key', 'church_weekly')->firstOrFail());

    return [$church, $treasurer, $form];
}

function p322Sabbath(string $date): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'weekly')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->firstOrFail();
}

function p322Giver(Church $church, User $treasurer, string $name, string $gender): Giver
{
    return p322In(fn () => Giver::query()->create([
        'conference_id' => $church->conference_id, 'church_id' => $church->id, 'name' => $name, 'name_normalised' => Giver::normalise($name),
        'gender' => $gender, 'notice_version' => 1, 'informed_at' => now(), 'added_by' => $treasurer->id,
    ]));
}

test('participants counts the named givers once each: 5 givers, one of them twice, and 2 loose rows are 5, saved and saved again (L322.1)', function () {
    [$church, $treasurer, $form] = p322Setup('Participants Church');
    $givers = collect([['Nakato Sarah', 'F'], ['Okello John', 'M'], ['Achan Grace', 'F'], ['Mukasa Paul', 'M'], ['Namubiru Ruth', 'F']])
        ->map(fn ($g) => p322Giver($church, $treasurer, $g[0], $g[1]));
    $rows = $givers->map(fn (Giver $g, int $i) => ['giver' => ['giver_id' => $g->id], 'receipt_no' => $i + 1, 'fund_tithe' => 1000])->all();
    $rows[] = ['giver' => ['giver_id' => $givers[0]->id], 'receipt_no' => 6, 'fund_tithe' => 500];
    $rows[] = ['giver' => ['loose' => true], 'receipt_no' => 7, 'fund_tithe' => 300];
    $rows[] = ['giver' => ['loose' => true], 'receipt_no' => 8, 'fund_tithe' => 200];

    $draft = p322In(function () use ($treasurer, $form, $rows) {
        $draft = SubmissionService::draft($treasurer, $form, p322Sabbath('2026-11-14'));
        SubmissionService::saveDraft($draft, ['cash_book' => $rows, 'statement' => ['brought_forward' => 0, 'less_payment' => 0]], [], $treasurer);

        return $draft->refresh();
    });
    expect($draft->answers['participants']['participants'])->toBe(5);

    // The app sends the stored answers back, with the cash book's _totals row: the stored table is keyed.
    expect($draft->answers['cash_book'])->toHaveKey('_totals');
    p322In(fn () => SubmissionService::saveDraft($draft, $draft->answers, [], $treasurer));
    expect($draft->refresh()->answers['participants']['participants'])->toBe(5)
        ->and($this->getJson("/api/v1/submissions/{$draft->id}", p322H($treasurer))->assertOk()->json('submission.answers.participants.participants'))->toBe(5);
});

test('a report of an audited period says closed on its payload and its list row; another week says null (L322.2)', function () {
    [$church, $treasurer, $form] = p322Setup('Closed Rows Church');
    $et = $this->makeUser('executive_treasurer');
    $auditor = $this->makeUser(Access::CHURCH_AUDITOR);
    $this->postJson('/api/v1/auditor-assignments', ['user_id' => $auditor->id, 'church_id' => $church->id, 'starts_on' => '2026-10-01'], p322H($et))->assertCreated();
    [$october, $november] = p322In(fn () => [
        SubmissionService::draft($treasurer, $form, p322Sabbath('2026-10-31')),
        SubmissionService::draft($treasurer, $form, p322Sabbath('2026-11-07')),
    ]);
    $closed = fn (Submission $s) => $this->getJson("/api/v1/submissions/{$s->id}", p322H($treasurer))->assertOk()->json('submission.closed');
    expect($closed($october))->toBeNull();

    $month = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('starts_on', '2026-10-01')->firstOrFail();
    $this->postJson('/api/v1/audit/periods', ['church_id' => $church->id, 'period_id' => $month->id], p322H($auditor))->assertCreated();

    expect($closed($october))->toBe('period_audited')->and($closed($november))->toBeNull();
    $rows = collect($this->getJson('/api/v1/submissions?form=church_weekly', p322H($treasurer))->assertOk()->json('data'))->keyBy('id');
    expect($rows)->toHaveKeys([$october->id, $november->id])
        ->and($rows[$october->id]['closed'])->toBe('period_audited')
        ->and($rows[$november->id]['closed'])->toBeNull();
});

/** Save a church_weekly draft of one Sabbath, with these cash-book rows, and return it fresh. */
function p325Draft(User $treasurer, Form $form, string $sabbath, array $rows): Submission
{
    return p322In(function () use ($treasurer, $form, $sabbath, $rows) {
        $draft = SubmissionService::draft($treasurer, $form, p322Sabbath($sabbath));
        SubmissionService::saveDraft($draft, ['cash_book' => $rows, 'statement' => ['brought_forward' => 0, 'less_payment' => 0]], [], $treasurer);

        return $draft->refresh();
    });
}

/** The cash book's rows in order, without `_totals`. */
function p325Rows(Submission $s): array
{
    return array_values(array_filter($s->answers['cash_book'], fn ($k) => $k !== '_totals', ARRAY_FILTER_USE_KEY));
}

test('a row reads only its own row: a saved cash book with two rows added after _totals stores 1,001, 20,000 and 20,000, and 41,001 in all (L325)', function () {
    [, $treasurer, $form] = p322Setup('Own Row Church');
    $draft = p325Draft($treasurer, $form, '2026-11-14', [['giver' => ['loose' => true], 'receipt_no' => 1, 'fund_sabbath_school' => 1001]]);
    expect($draft->answers['cash_book'])->toHaveKey('_totals');

    // The app adds two rows to the stored object (after its _totals) and sends their cells as paths.
    $answers = $draft->answers;
    $paths = [];
    foreach ([1, 2] as $i) {
        $answers['cash_book'][$i] = ['giver' => ['loose' => true], 'receipt_no' => $i + 1, 'fund_tithe' => 20000];
        array_push($paths, "cash_book.{$i}.giver", "cash_book.{$i}.receipt_no", "cash_book.{$i}.fund_tithe");
    }
    $check = function (Submission $s) {
        $rows = p325Rows($s);
        $totals = $s->answers['cash_book']['_totals'];
        expect(array_map(fn ($r) => $r['receipt_total'] + 0, $rows))->toBe([1001, 20000, 20000])
            ->and($totals['receipt_total'] + 0)->toBe(41001)
            ->and($totals['fund_tithe'] + 0)->toBe(40000)
            ->and($totals['fund_sabbath_school'] + 0)->toBe(1001)
            ->and($totals['combined_lcb'] + 0)->toEqual($rows[0]['combined_lcb'] + 0)
            ->and([$rows[1]['combined_lcb'] ?? 0, $rows[2]['combined_lcb'] ?? 0])->toEqual([0, 0]);
    };
    p322In(fn () => SubmissionService::saveDraft($draft, $answers, [], $treasurer, $paths, $draft->answers_version));
    $check($draft->refresh());

    // Saved again as a whole, with the stale stored values: the same figures.
    p322In(fn () => SubmissionService::saveDraft($draft, $draft->answers, [], $treasurer));
    $check($draft->refresh());
});

test('a cleared middle row of a repeating table is removed, not overwritten by the next row, without and with _totals stored (L327.2)', function () {
    [, $treasurer, $form] = p322Setup('Cleared Row Church');
    $rows = [
        ['giver' => ['loose' => true], 'receipt_no' => 1, 'fund_tithe' => 1000],
        ['giver' => ['loose' => true], 'receipt_no' => 2, 'fund_tithe' => 2000],
        ['giver' => ['loose' => true], 'receipt_no' => 3, 'fund_tithe' => 3000],
    ];
    $clearB = fn () => array_map(fn ($c) => "cash_book.1.{$c}", ['giver', 'receipt_no', 'fund_tithe']);

    foreach (['2026-11-07' => false, '2026-11-14' => true] as $sabbath => $withTotals) {
        $draft = p325Draft($treasurer, $form, $sabbath, $rows);
        $answers = $draft->answers;
        if (! $withTotals) {
            // As first sent: a list of rows, no _totals stored.
            $answers['cash_book'] = p325Rows($draft);
            p322In(fn () => Submission::withoutGlobalScopes()->whereKey($draft->id)->update(['answers' => json_encode($answers)]));
            $draft->refresh();
            expect($draft->answers['cash_book'])->not->toHaveKey('_totals');
        } else {
            expect($draft->answers['cash_book'])->toHaveKey('_totals');
        }
        // The screen clears every cell of the middle row and sends their paths.
        $cleared = p325Rows($draft);
        $cleared[1] = ['giver' => null, 'receipt_no' => null, 'fund_tithe' => null];
        $answers['cash_book'] = $cleared;
        p322In(fn () => SubmissionService::saveDraft($draft, $answers, [], $treasurer, $clearB(), $draft->answers_version));

        $after = p325Rows($draft->refresh());
        expect(array_column($after, 'receipt_no'))->toBe([1, 3])
            ->and(array_map(fn ($r) => $r['fund_tithe'] + 0, $after))->toBe([1000, 3000])
            ->and($draft->answers['cash_book']['_totals']['fund_tithe'] + 0)->toBe(4000);
    }
});

test('removing a middle row of a stored table renumbers its rows and keeps _totals, leaving no gap (L327.2)', function () {
    [, $treasurer, $form] = p322Setup('Removed Row Church');
    $draft = p325Draft($treasurer, $form, '2026-11-14', [
        ['giver' => ['loose' => true], 'receipt_no' => 1, 'fund_tithe' => 1000],
        ['giver' => ['loose' => true], 'receipt_no' => 2, 'fund_tithe' => 2000],
        ['giver' => ['loose' => true], 'receipt_no' => 3, 'fund_tithe' => 3000],
    ]);
    expect($draft->answers['cash_book'])->toHaveKey('_totals');
    // The path names the whole middle row, which the client no longer holds.
    $answers = $draft->answers;
    unset($answers['cash_book'][1]);
    p322In(fn () => SubmissionService::saveDraft($draft, $answers, [], $treasurer, ['cash_book.1'], $draft->answers_version));

    $book = $draft->refresh()->answers['cash_book'];
    expect(array_keys($book))->toBe([0, 1, '_totals'])
        ->and(array_column(p325Rows($draft), 'receipt_no'))->toBe([1, 3])
        ->and($book['_totals']['fund_tithe'] + 0)->toBe(4000);
});

/** The church's assistant treasurer, who fills the same weekly reports (D63). */
function p330Assistant(Church $church): User
{
    $assistant = test()->makeUser(Access::CHURCH_TREASURER);
    p322In(fn () => Posting::query()->create([
        'user_id' => $assistant->id, 'post_type' => Posting::TYPE_CHURCH, 'position' => Posting::ASSISTANT_TREASURER,
        'district_id' => $church->district_id, 'church_id' => $church->id, 'status' => 'active', 'starts_on' => '2026-01-01',
    ]));
    StructureTimeline::forget();

    return $assistant;
}

/** Three loose-cash rows of tithe: 1,000, 2,000 and 3,000, receipts 1 to 3. */
function p330Rows(): array
{
    return array_map(fn ($i) => ['giver' => ['loose' => true], 'receipt_no' => $i, 'fund_tithe' => $i * 1000], [1, 2, 3]);
}

test('a concurrent edit of a row after a cleared middle row is a conflict, not a new part-row (L330.1, D66)', function () {
    [$church, $treasurer, $form] = p322Setup('Concurrent Rows Church');
    $assistant = p330Assistant($church);
    $draft = p325Draft($treasurer, $form, '2026-11-14', p330Rows());
    $base = $draft->answers_version;
    $seen = p325Rows($draft);

    // The treasurer clears the middle row: [A, C] is stored, and rows 1 and 2 count as changed.
    $cleared = $seen;
    $cleared[1] = ['giver' => null, 'receipt_no' => null, 'fund_tithe' => null];
    $this->putJson("/api/v1/submissions/{$draft->id}", [
        'answers' => ['cash_book' => $cleared], 'changed_paths' => ['cash_book.1.giver', 'cash_book.1.receipt_no', 'cash_book.1.fund_tithe'], 'base_version' => $base,
    ], p322H($treasurer))->assertOk();
    $recorded = p322In(fn () => DraftFieldEdit::query()->where('submission_id', $draft->id)->where('user_id', $treasurer->id)->pluck('field_path')->all());
    expect($recorded)->toContain('cash_book.1', 'cash_book.2');

    // The assistant, still on the old [A, B, C], changes C (row 2): a conflict, nothing written there.
    $mine = $seen;
    $mine[2]['fund_tithe'] = 3500;
    $this->putJson("/api/v1/submissions/{$draft->id}", [
        'answers' => ['cash_book' => $mine], 'changed_paths' => ['cash_book.2.fund_tithe'], 'base_version' => $base,
    ], p322H($assistant))->assertStatus(409)->assertJsonPath('error.code', 'draft_conflict')
        ->assertJsonPath('error.details.paths.0.path', 'cash_book.2.fund_tithe')
        ->assertJsonPath('error.details.dropped_rows', []);

    $rows = p325Rows($draft->refresh());
    expect(array_column($rows, 'receipt_no'))->toBe([1, 3])
        ->and(array_map(fn ($r) => $r['fund_tithe'] + 0, $rows))->toBe([1000, 3000]);
});

test('an offline save across a version move that clears a middle row stores [A, C] (L330.2, D45)', function () {
    [, $treasurer, $form] = p322Setup('Moved Version Church');
    $draft = p325Draft($treasurer, $form, '2026-11-14', p330Rows());
    $seen = p325Rows($draft);
    // A later version (the same content) that the draft has since moved to, as a publish moves it (D45).
    $old = p322In(fn () => FormVersion::query()->findOrFail($draft->form_version_id));
    $new = p322In(function () use ($old) {
        $copy = $old->replicate(['alive_key']);
        $copy->version = $old->version + 1;
        $copy->published_at = now();
        $copy->save();

        return $copy;
    });
    p322In(fn () => Submission::query()->whereKey($draft->id)->update(['form_version_id' => $new->id]));

    // The phone was offline on the old version: it clears the middle row and sends its paths.
    $cleared = $seen;
    $cleared[1] = ['giver' => null, 'receipt_no' => null, 'fund_tithe' => null];
    $this->putJson("/api/v1/submissions/{$draft->id}", [
        'answers' => ['cash_book' => $cleared], 'changed_paths' => ['cash_book.1.giver', 'cash_book.1.receipt_no', 'cash_book.1.fund_tithe'],
        'base_version' => $draft->answers_version, 'form_version' => $old->version,
    ], p322H($treasurer))->assertOk();

    $rows = p325Rows($draft->refresh());
    expect($draft->form_version_id)->toBe($new->id)
        ->and(array_column($rows, 'receipt_no'))->toBe([1, 3])
        ->and(array_map(fn ($r) => $r['fund_tithe'] + 0, $rows))->toBe([1000, 3000]);
});

test('the _district block is cleaned like any block, and the rows a dropped row moved are named (L330.4, L330.1)', function () {
    $definition = new Definition([
        'schema_version' => 2, 'key' => 'block_rows', 'title' => ['en' => 'BLOCK ROWS'],
        'cycle' => 'quarterly', 'subject_level' => 'district', 'entry_mode' => 'district',
        'sections' => [['key' => 'church', 'layout' => 'blocks', 'block_sections' => [
            ['key' => 'items', 'layout' => 'repeating_table', 'columns' => [['key' => 'name', 'type' => 'text']]],
        ]]],
    ]);
    $moved = [];
    $args = [$definition, ['church' => [
        '_district' => ['items' => [['name' => 'a'], ['name' => null], ['name' => 'c']]],
        'church_1' => ['items' => [['name' => 'x']]],
    ]], &$moved];
    $out = (new ReflectionMethod(SubmissionService::class, 'dropBlankRows'))->invokeArgs(null, $args);

    expect($out['church']['_district']['items'])->toBe([['name' => 'a'], ['name' => 'c']])
        ->and($out['church']['church_1']['items'])->toBe([['name' => 'x']])
        ->and($moved)->toBe(['church._district.items.1', 'church._district.items.2']);
});

test('a version move renumbers a stored table with a gap: {0, 2, _totals} comes out {0, 1, _totals} with the same rows (L332 N2, D45)', function () {
    [, $treasurer, $form] = p322Setup('Gap Rows Church');
    $current = p322In(fn () => FormImpact::currentPeriod('weekly', (int) $form->conference_id));
    $draft = p322In(function () use ($treasurer, $form, $current) {
        $draft = SubmissionService::draft($treasurer, $form, $current);
        SubmissionService::saveDraft($draft, ['cash_book' => array_slice(p330Rows(), 0, 2), 'statement' => ['brought_forward' => 0, 'less_payment' => 0]], [], $treasurer);

        return $draft->refresh();
    });
    // Older data: the second row stored under key 2.
    $answers = $draft->answers;
    $answers['cash_book'] = [0 => $answers['cash_book'][0], 2 => $answers['cash_book'][1], '_totals' => $answers['cash_book']['_totals']];
    p322In(fn () => Submission::query()->whereKey($draft->id)->update(['answers' => json_encode($answers)]));
    expect(array_keys($draft->refresh()->answers['cash_book']))->toBe([0, 2, '_totals']);

    $old = p322In(fn () => FormVersion::query()->findOrFail($draft->form_version_id));
    $moved = p322In(function () use ($old, $form, $treasurer) {
        $new = $old->replicate(['alive_key']);
        $new->forceFill(['version' => $old->version + 1, 'published_at' => now(), 'applies_from' => null, 'applies_to_current_period' => true])->save();

        return VersionMove::moveDrafts($form, $new, $treasurer);
    });

    $book = $draft->refresh()->answers['cash_book'];
    expect($moved)->toBe(1)
        ->and(array_keys($book))->toBe([0, 1, '_totals'])
        ->and(array_column(p325Rows($draft), 'receipt_no'))->toBe([1, 2])
        ->and(array_map(fn ($r) => $r['fund_tithe'] + 0, p325Rows($draft)))->toBe([1000, 2000])
        ->and($book['_totals']['fund_tithe'] + 0)->toBe(3000);
});

test('an empty declaration table never stands in for the funds remitted cash: grand_total adds funds_remitted.cash (L333)', function () {
    [, $treasurer, $form] = p322Setup('Empty Cash Church');
    $draft = p322In(function () use ($treasurer, $form) {
        $draft = SubmissionService::draft($treasurer, $form, p322Sabbath('2026-11-14'));
        SubmissionService::saveDraft($draft, [
            'cash_book' => [['giver' => ['loose' => true], 'receipt_no' => 1, 'fund_tithe' => 900]],
            'funds_remitted' => ['cash' => 500, 'bankslips_cash' => 300, 'bankslips_cheques' => 100],
            'statement' => ['brought_forward' => 0, 'less_payment' => 0],
        ], [], $treasurer);

        return $draft->refresh();
    });
    // Saved, as stored; and recalculated from answers whose declaration `cash` holds no rows at all.
    $definition = new Definition($draft->formVersion->definition);
    $answers = $draft->answers;
    $answers['cash'] = [];
    $again = Calculator::recalculate($definition, $answers);

    expect($draft->answers['funds_remitted']['grand_total'] + 0)->toBe(900)
        ->and($again['cash'])->toBe([])
        ->and($again['funds_remitted']['grand_total'] + 0)->toBe(900);
});

/** PUT the draft save; returns the response. */
function p334Put(User $user, Submission $draft, array $answers, ?array $paths, ?int $formVersion = null): TestResponse
{
    return test()->putJson("/api/v1/submissions/{$draft->id}", array_filter([
        'answers' => $answers, 'changed_paths' => $paths, 'base_version' => $draft->refresh()->answers_version, 'form_version' => $formVersion,
    ], fn ($v) => $v !== null), p322H($user))->assertOk();
}

/** The save's `dropped_rows`, checked to be a JSON object, as an array. */
function p334Dropped(TestResponse $response): array
{
    $dropped = json_decode($response->getContent())->submission->dropped_rows ?? null;
    expect($dropped)->toBeInstanceOf(stdClass::class);

    return json_decode(json_encode($dropped), true);
}

test('the save names the rows it dropped: a cleared middle row is {"cash_book": [1]}; nothing dropped is {} (L334)', function () {
    [, $treasurer, $form] = p322Setup('Dropped Middle Church');
    $draft = p325Draft($treasurer, $form, '2026-11-14', p330Rows());
    $rows = p325Rows($draft);

    // Nothing dropped: an object with no keys, with and without paths.
    $rows[0]['fund_tithe'] = 1100;
    expect(p334Dropped(p334Put($treasurer, $draft, ['cash_book' => $rows], ['cash_book.0.fund_tithe'])))->toBe([]);
    expect(p334Dropped(p334Put($treasurer, $draft, ['cash_book' => $rows, 'statement' => ['brought_forward' => 0, 'less_payment' => 0]], null)))->toBe([]);

    $rows[1] = ['giver' => null, 'receipt_no' => null, 'fund_tithe' => null];
    $response = p334Put($treasurer, $draft, ['cash_book' => $rows], ['cash_book.1.giver', 'cash_book.1.receipt_no', 'cash_book.1.fund_tithe']);
    expect(p334Dropped($response))->toBe(['cash_book' => [1]])
        ->and(array_column(p325Rows($draft->refresh()), 'receipt_no'))->toBe([1, 3]);
});

test('the save names a trailing blank row: [A, B, C, {}] is {"cash_book": [3]}, with and without paths (L334)', function () {
    [, $treasurer, $form] = p322Setup('Dropped Trailing Church');
    $draft = p325Draft($treasurer, $form, '2026-11-14', p330Rows());
    $rows = [...p325Rows($draft), []];

    expect(p334Dropped(p334Put($treasurer, $draft, ['cash_book' => $rows], ['cash_book.3'])))->toBe(['cash_book' => [3]]);
    expect(p334Dropped(p334Put($treasurer, $draft, ['cash_book' => $rows, 'statement' => ['brought_forward' => 0, 'less_payment' => 0]], null)))->toBe(['cash_book' => [3]])
        ->and(array_column(p325Rows($draft->refresh()), 'receipt_no'))->toBe([1, 2, 3]);
});

test('a block\'s table is named <section>.<block>.<table>, with and without paths (L334)', function () {
    $submission = new Submission;
    $submission->answers = ['church' => ['church_1' => ['items' => [['name' => 'a'], ['name' => 'b']]]]];
    $submission->setRelation('formVersion', new FormVersion(['definition' => [
        'schema_version' => 2, 'key' => 'block_rows', 'title' => ['en' => 'BLOCK ROWS'],
        'cycle' => 'quarterly', 'subject_level' => 'district', 'entry_mode' => 'district',
        'sections' => [['key' => 'church', 'layout' => 'blocks', 'block_sections' => [
            ['key' => 'items', 'layout' => 'repeating_table', 'columns' => [['key' => 'name', 'type' => 'text']]],
        ]]],
    ]]));
    $sent = ['church' => ['church_1' => ['items' => [['name' => 'a'], ['name' => null], ['name' => 'c']]]]];

    foreach ([['church.church_1.items.1.name', 'church.church_1.items.2.name'], null] as $paths) {
        $moved = [];
        $dropped = [];
        $out = SubmissionService::applyPaths($submission, $sent, $paths, $moved, $dropped);
        expect($dropped)->toBe(['church.church_1.items' => [1]])
            ->and($out['church']['church_1']['items'])->toBe([['name' => 'a'], ['name' => 'c']]);
    }
});

test('a save across a version move names the rows it dropped, with and without paths (L334, D45)', function () {
    [, $treasurer, $form] = p322Setup('Dropped Moved Church');
    $draft = p325Draft($treasurer, $form, '2026-11-14', p330Rows());
    $seen = p325Rows($draft);
    $old = p322In(fn () => FormVersion::query()->findOrFail($draft->form_version_id));
    $new = p322In(function () use ($old) {
        $copy = $old->replicate(['alive_key']);
        $copy->forceFill(['version' => $old->version + 1, 'published_at' => now()])->save();

        return $copy;
    });
    p322In(fn () => Submission::query()->whereKey($draft->id)->update(['form_version_id' => $new->id]));

    $cleared = $seen;
    $cleared[1] = ['giver' => null, 'receipt_no' => null, 'fund_tithe' => null];
    $response = p334Put($treasurer, $draft, ['cash_book' => $cleared], ['cash_book.1.giver', 'cash_book.1.receipt_no', 'cash_book.1.fund_tithe'], $old->version);
    expect(p334Dropped($response))->toBe(['cash_book' => [1]])
        ->and(array_column(p325Rows($draft->refresh()), 'receipt_no'))->toBe([1, 3]);

    // A whole document from the old screen with an empty last row.
    $whole = [...p325Rows($draft), ['giver' => null, 'receipt_no' => null]];
    $response = p334Put($treasurer, $draft, ['cash_book' => $whole, 'statement' => ['brought_forward' => 0, 'less_payment' => 0]], null, $old->version);
    expect(p334Dropped($response))->toBe(['cash_book' => [2]])
        ->and(array_column(p325Rows($draft->refresh()), 'receipt_no'))->toBe([1, 3]);
});

test('a roll-up form\'s save keeps dropped_rows an object beside rollup_ignored (L334)', function () {
    p322Setup('Rollup Save Church');
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $q4 = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();
    $id = $this->postJson("/api/v1/forms/stewardship_q/periods/{$q4->id}/draft", [], p322H($pastor))->assertSuccessful()->json('submission.id');
    $answers = $this->getJson("/api/v1/submissions/{$id}", p322H($pastor))->assertOk()->json('submission.answers');

    $saved = $this->putJson("/api/v1/submissions/{$id}", ['answers' => $answers], p322H($pastor))->assertOk();
    $body = json_decode($saved->getContent());
    expect($body->submission->dropped_rows)->toBeInstanceOf(stdClass::class)
        ->and((array) $body->submission->dropped_rows)->toBe([])
        ->and($saved->json())->toHaveKey('rollup_ignored');
});
