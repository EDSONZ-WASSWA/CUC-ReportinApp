<?php

use App\Forms\FundExpansion;
use App\Models\AuditLog;
use App\Models\Church;
use App\Models\Form;
use App\Models\Giver;
use App\Models\Period;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\SubmissionRevision;
use App\Models\TreasuryWeekTotal;
use App\Models\User;
use App\Services\SignOffService;
use App\Services\SubmissionService;
use App\Services\Treasury\RollupFill;
use App\Services\Treasury\TreasuryRollups;
use App\Support\Access;
use App\Support\CurrentConference;
use Database\Seeders\ProposedFormsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/*
 * Phase 11 (L300 to L310): the proposed weekly report on a scratch database: the fund columns from
 * the setting, givers in the cash book, the slip before the pastor confirms, week totals with the
 * 50% split, roll-ups, the Official Use record, the usual-range check, findings and "Audited".
 */

function p11wH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p11wIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

/** The church, its treasurer, the district pastor and the published proposal. */
function p11wSetup(string $name = 'Weekly Church'): array
{
    $district = test()->district('Makerere');
    $church = p11wIn(fn () => Church::query()->create(['district_id' => $district->id, 'name' => $name, 'type' => 'organised']));
    $treasurer = test()->makeUser(Access::CHURCH_TREASURER);
    p11wIn(fn () => Posting::query()->create([
        'user_id' => $treasurer->id, 'post_type' => Posting::TYPE_CHURCH, 'position' => Posting::CHURCH_TREASURER,
        'district_id' => $district->id, 'church_id' => $church->id, 'status' => 'active', 'starts_on' => now()->subDay()->toDateString(),
    ]));
    $pastor = test()->makeUser('district_pastor', $district);
    p11wIn(fn () => (new ProposedFormsSeeder)->run());
    $form = p11wIn(fn () => Form::query()->where('key', 'church_weekly')->firstOrFail());

    return [$church, $treasurer, $pastor, $form];
}

function p11wGiver(Church $church, User $treasurer, string $name, string $gender = 'F'): Giver
{
    return p11wIn(fn () => Giver::query()->create([
        'conference_id' => $church->conference_id, 'church_id' => $church->id, 'name' => $name, 'name_normalised' => Giver::normalise($name),
        'gender' => $gender, 'notice_version' => 1, 'informed_at' => now(), 'added_by' => $treasurer->id,
    ]));
}

function p11wSabbath(string $date): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'weekly')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->firstOrFail();
}

/** Draft, save and send a week: rows of [giver, receipt, tithe, sabbath school, divine offering]. */
function p11wSend(User $treasurer, Form $form, Period $period, array $rows): Submission
{
    return p11wIn(function () use ($treasurer, $form, $period, $rows) {
        $draft = SubmissionService::draft($treasurer, $form, $period);
        $cash = array_map(fn ($r) => [
            'giver' => $r[0] === null ? ['loose' => true] : ['giver_id' => $r[0]->id], 'receipt_no' => $r[1],
            'fund_tithe' => $r[2], 'fund_sabbath_school' => $r[3], 'fund_divine_offering' => $r[4],
        ], $rows);
        SubmissionService::saveDraft($draft, ['cash_book' => $cash, 'statement' => ['brought_forward' => 0, 'less_payment' => 0]], [], $treasurer);
        $warnings = array_column(array_filter(SubmissionService::preview($draft->refresh())['violations'], fn ($v) => $v['severity'] === 'warning'), 'id');

        return SubmissionService::submit($draft->refresh(), $treasurer, $warnings);
    });
}

test('the proposal is published only by its own seeder, with the fund list expanded (D1, L302.5)', function () {
    expect(Form::withoutGlobalScope('conference')->where('key', 'church_weekly')->exists())->toBeFalse();
    [, , , $form] = p11wSetup();
    $definition = p11wIn(fn () => $form->currentVersion->definition);
    $cashBook = collect($definition['sections'])->firstWhere('key', 'cash_book');
    $keys = array_column($cashBook['columns'], 'key');
    expect($keys)->toContain('giver', 'receipt_no', 'receipt_total', 'fund_tithe', 'fund_sabbath_school', 'local_1', 'local_4', 'combined_lcb')
        ->and($cashBook['columns_from']['expanded']['combined_local_pct'])->toBe(50)
        ->and($form->filler)->toBe('treasury')->and($form->requires_sign_off)->toBeTrue();
    expect(FundExpansion::needed($definition))->toBeTrue();
    // The guard: a live database name is refused.
    config(['database.connections.'.config('database.default').'.database' => 'cuc_v3']);
    expect(fn () => ProposedFormsSeeder::assertScratch())->toThrow(RuntimeException::class);
});

test('a week is sent, waits for its slip, is confirmed and writes its totals with the 50% split (L305, L307)', function () {
    Storage::fake('local');
    [$church, $treasurer, $pastor, $form] = p11wSetup();
    $ruth = p11wGiver($church, $treasurer, 'Achieng Ruth');
    $period = p11wSabbath('2026-11-14');

    $sent = p11wSend($treasurer, $form, $period, [[$ruth, 101, 100000, 3001, 7000], [null, 102, 0, 1000, 2000]]);
    expect($sent->status)->toBe('submitted');
    $row = $sent->answers['cash_book'][0];
    expect($row['giver'])->toBe(['giver_id' => $ruth->id, 'name' => 'Achieng Ruth', 'gender' => 'F']);
    expect($sent->answers['cash_book'][1]['giver'])->toBe(['loose' => true]);

    // A second send is refused (D63).
    $this->postJson("/api/v1/submissions/{$sent->id}/submit", [], p11wH($treasurer))->assertStatus(409)->assertJsonPath('error.code', 'already_sent');

    $show = $this->getJson("/api/v1/submissions/{$sent->id}", p11wH($pastor))->assertOk();
    expect($show->json('submission.sign_off.deposit_slip_missing') ?? $show->json('sign_off.deposit_slip_missing'))->toBeTrue();
    $this->postJson("/api/v1/submissions/{$sent->id}/sign-off", [], p11wH($pastor))
        ->assertStatus(409)->assertJsonPath('error.code', 'deposit_slip_required')->assertJsonPath('error.details.field', 'deposit_slips');

    // The slip after send: a banking date and an amount are required.
    $file = fn () => UploadedFile::fake()->create('slip.pdf', 20, 'application/pdf');
    $this->post("/api/v1/submissions/{$sent->id}/attachments", ['file' => $file(), 'field_key' => 'deposit_slips'], p11wH($treasurer))->assertStatus(422);
    $slip = $this->post("/api/v1/submissions/{$sent->id}/attachments", [
        'file' => $file(), 'field_key' => 'deposit_slips', 'banking_date' => '2026-11-15', 'amount' => '113001.00',
    ], p11wH($treasurer))->assertCreated()->json('attachment');
    expect($slip['banking_date'])->toBe('2026-11-15')->and($slip['amount'])->toBe('113001.0000');
    $this->patchJson("/api/v1/attachments/{$slip['id']}", ['amount' => '113001.5'], p11wH($treasurer))->assertOk()->assertJsonPath('attachment.amount', '113001.5000');

    $this->postJson("/api/v1/submissions/{$sent->id}/sign-off", [], p11wH($pastor))->assertOk();
    $final = $sent->refresh();
    expect($final->finalised_at)->not->toBeNull();
    $this->post("/api/v1/submissions/{$sent->id}/attachments", ['file' => $file(), 'field_key' => 'deposit_slips', 'banking_date' => '2026-11-15', 'amount' => '1'], p11wH($treasurer))
        ->assertStatus(409)->assertJsonPath('error.code', 'finalised');

    $totals = TreasuryWeekTotal::withoutGlobalScope('conference')->where('submission_id', $sent->id)->get()->keyBy(fn ($t) => $t->line.':'.$t->fund_key);
    expect((string) $totals['fund:tithe']->amount)->toBe('100000.0000')
        ->and((string) $totals['fund:tithe']->remitted)->toBe('100000.0000')
        ->and($totals['fund:tithe']->sabbath_on->toDateString())->toBe('2026-11-14')
        ->and($totals['fund:tithe']->is_final)->toBeTrue();
    // Combined group: 4001 + 9000 = 13001; remitted round(13001 * 0.5, 4) = 6500.5, local the rest.
    expect((string) $totals['group:combined_offering']->amount)->toBe('13001.0000')
        ->and((string) $totals['group:combined_offering']->remitted)->toBe('6500.5000')
        ->and((string) $totals['group:combined_offering']->retained)->toBe('6500.5000');

    $sum = fn (array $selector, string $measure) => TreasuryRollups::sum([$church->id], '2026-11-01', '2026-11-30', $selector, $measure)['value'];
    expect($sum(['fund' => 'tithe'], 'total'))->toBe('100000.0000')
        ->and($sum([], 'total'))->toBe('113001.0000')
        ->and($sum([], 'remitted'))->toBe('106500.5000')
        ->and($sum(['kind' => 'combined'], 'local'))->toBe('6500.5000');

    // The register (#19): one row per giver and one for loose cash, D2 only, audited (L308).
    $november = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('starts_on', '2026-11-01')->firstOrFail();
    $views = AuditLog::withoutGlobalScope('conference')->where('action', 'giving.view')->count();
    $register = $this->getJson("/api/v1/treasury/register?church={$church->id}&period={$november->id}", p11wH($pastor))
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    $rows = $register['document']['tables'][0]['rows'];
    expect(array_column($rows, 1))->toBe(['Achieng Ruth', 'Loose cash'])->and($rows[0][2])->toBe('F')->and($rows[0][3])->toBe('')
        ->and($register['meta']['weeks_final'])->toBe(1)->and($register['meta']['givers'])->toBe(1);
    expect(AuditLog::withoutGlobalScope('conference')->where('action', 'giving.view')->count())->toBe($views + 1);
    $this->get("/api/v1/treasury/register.pdf?church={$church->id}&period={$november->id}", p11wH($pastor))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->getJson("/api/v1/treasury/register?church={$church->id}&period={$november->id}", p11wH($this->makeUser('departmental_director')))->assertForbidden();
    // The analysis (#20): no names, by month.
    $analysis = $this->getJson("/api/v1/treasury/analysis?district={$church->district_id}&year=2026", p11wH($this->makeUser('executive_treasurer')))->assertOk()->json();
    $block = collect($analysis['document']['tables'])->firstWhere('caption', 'Weekly Church');
    expect($block['rows'][0][0])->toBe('Tithe')->and($block['rows'][0][11])->toBe('100,000.00')->and(json_encode($analysis))->not->toContain('Achieng');

    // Not final again after a return clears the confirmation.
    p11wIn(fn () => SignOffService::clear($final, 'returned'));
    expect(TreasuryWeekTotal::withoutGlobalScope('conference')->where('submission_id', $sent->id)->where('is_final', true)->count())->toBe(0);
});

test('the Executive Treasurer records the Official Use receipt; others cannot (L305.4, B2)', function () {
    Storage::fake('local');
    [$church, $treasurer, , $form] = p11wSetup('Receipt Church');
    $sent = p11wSend($treasurer, $form, p11wSabbath('2026-11-14'), [[null, 1, 5000, 0, 0]]);
    $et = $this->makeUser('executive_treasurer');
    $president = $this->makeUser('president');
    $body = ['received_by' => 'Office cashier', 'date' => '2026-11-15', 'receipt_no' => 'R-0042'];
    $this->putJson("/api/v1/submissions/{$sent->id}/conference-receipt", $body, p11wH($president))->assertForbidden();
    $this->putJson("/api/v1/submissions/{$sent->id}/conference-receipt", $body, p11wH($et))
        ->assertOk()->assertJsonPath('sign_off.conference_receipt.receipt_no', 'R-0042')->assertJsonPath('sign_off.conference_receipt.recorded_by.id', $et->id);
    expect($sent->refresh()->status)->toBe('submitted');
    $this->deleteJson("/api/v1/submissions/{$sent->id}/conference-receipt", [], p11wH($et))->assertOk()->assertJsonPath('sign_off.conference_receipt', null);
    expect(AuditLog::withoutGlobalScope('conference')->whereIn('action', ['treasury.receipt.record', 'treasury.receipt.clear'])->count())->toBe(2);

    // B5: the whole report is landscape; the declaration alone is portrait, from the same model.
    $this->get("/api/v1/submissions/{$sent->id}/pdf", p11wH($et))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $declaration = $this->get("/api/v1/submissions/{$sent->id}/pdf?part=declaration", p11wH($et))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($declaration->headers->get('Content-Disposition'))->toContain('-declaration.pdf');
    $this->get("/api/v1/submissions/{$sent->id}/pdf?part=other", p11wH($et))->assertStatus(422);
});

test('an amount far outside the church\'s usual range is a server warning at the dry run (L306)', function () {
    [$church, $treasurer, , $form] = p11wSetup('Range Church');
    $earlier = p11wSend($treasurer, $form, p11wSabbath('2026-10-31'), [[null, 1, 100000, 0, 0]]);
    // Six earlier final weeks of tithe around 100,000.
    foreach ([95000, 100000, 102000, 98000, 101000, 99000] as $i => $amount) {
        // One report per week (a week's totals are one row per fund of one report).
        $week = p11wIn(function () use ($earlier, $i) {
            $copy = $earlier->replicate(['alive_key', 'subject_key', 'reference_no']);
            $copy->period_id = p11wSabbath(now()->subWeeks($i + 3)->toDateString())->id;
            $copy->save();

            return $copy;
        });
        p11wIn(fn () => TreasuryWeekTotal::query()->create([
            'church_id' => $church->id, 'district_id' => $church->district_id,
            'submission_id' => $week->id, 'revision_version' => 1, 'sabbath_on' => now()->subWeeks($i + 3)->toDateString(),
            'line' => 'fund', 'fund_key' => 'tithe', 'kind' => 'trust', 'amount' => $amount, 'remitted' => $amount, 'retained' => 0,
            'currency_code' => 'UGX', 'is_final' => true,
        ]));
    }
    $violations = p11wIn(function () use ($treasurer, $form) {
        $draft = SubmissionService::draft($treasurer, $form, p11wSabbath('2026-11-14'));
        SubmissionService::saveDraft($draft, ['cash_book' => [['giver' => ['loose' => true], 'receipt_no' => 1, 'fund_tithe' => 5000000]]], [], $treasurer);

        return SubmissionService::preview($draft->refresh())['violations'];
    });
    $range = collect($violations)->firstWhere('id', 'usual_range.tithe');
    expect($range)->not->toBeNull()->and($range['severity'])->toBe('warning')->and($range['server'])->toBeTrue()
        ->and($range['meta']['median'])->toBe('99500.0000')->and($range['meta']['weeks'])->toBe(6);
});

test('a live church\'s rollup figure is the sum of its final weeks (L307.4)', function () {
    [$church, $treasurer, , $form] = p11wSetup('Rollup Church');
    $week = p11wSend($treasurer, $form, p11wSabbath('2026-11-07'), [[null, 1, 10, 0, 0]]);
    $quarter = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();
    expect(RollupFill::range($quarter, 'month_2', (int) $church->conference_id))->toBe(['2026-11-01', '2026-11-30'])
        ->and(RollupFill::sabbaths('2026-11-01', '2026-11-30'))->toBe(4);
    p11wIn(fn () => TreasuryWeekTotal::query()->create([
        'church_id' => $church->id, 'district_id' => $church->district_id, 'submission_id' => $week->id,
        'revision_version' => 1, 'sabbath_on' => '2026-11-07', 'line' => 'fund', 'fund_key' => 'tithe', 'kind' => 'trust',
        'amount' => '1250.1250', 'remitted' => '1250.1250', 'retained' => 0, 'currency_code' => 'UGX', 'is_final' => true,
    ]));
    $definition = ['sections' => [['key' => 'tithe', 'layout' => 'church_table', 'columns' => [
        ['key' => 'm2_received', 'type' => 'currency', 'rollup' => ['fund' => 'tithe', 'measure' => 'total', 'part' => 'month_2']],
    ]]]];
    $submission = new Submission(['conference_id' => $church->conference_id, 'district_id' => $church->district_id]);
    $submission->setRelation('period', $quarter);
    $answers = ['tithe' => ['c1' => ['_church_id' => $church->id, 'm2_received' => 9]]];
    // Not live: typed as before.
    [$same, $meta] = p11wIn(fn () => RollupFill::apply($submission, $definition, $answers));
    expect($same)->toBe($answers)->and($meta)->toBe([]);
    $church->forceFill(['treasury_live_from' => '2026-10-01'])->save();
    [$filled, $meta] = p11wIn(fn () => RollupFill::apply($submission, $definition, $answers));
    expect($filled['tithe']['c1']['m2_received'])->toBe(1250.125)
        ->and($meta['tithe.c1.m2_received'])->toMatchArray(['value' => '1250.1250', 'weeks_final' => 1, 'weeks_expected' => 4, 'locked' => true]);
});

test('an auditor\'s accepted finding is an audit adjustment; an audited period refuses edits (L310.4, L310.5)', function () {
    Storage::fake('local');
    [$church, $treasurer, $pastor, $form] = p11wSetup('Finding Church');
    $et = $this->makeUser('executive_treasurer');
    $auditor = $this->makeUser(Access::CHURCH_AUDITOR);
    $this->postJson('/api/v1/auditor-assignments', ['user_id' => $auditor->id, 'church_id' => $church->id, 'starts_on' => '2026-10-01'], p11wH($et))->assertCreated();
    $sent = p11wSend($treasurer, $form, p11wSabbath('2026-10-31'), [[null, 1, 5000, 0, 0]]);

    $finding = $this->postJson("/api/v1/submissions/{$sent->id}/findings", [
        'note' => 'Tithe counted twice', 'correction' => ['path' => 'cash_book.0.fund_tithe', 'value' => 2500],
    ], p11wH($auditor))->assertCreated()->json('finding');
    expect($finding['status'])->toBe('open')->and($finding['correction']['old'])->toEqual(5000);
    $this->postJson("/api/v1/findings/{$finding['id']}/confirm", [], p11wH($pastor))->assertStatus(409)->assertJsonPath('error.code', 'finding_not_answered');
    $this->postJson("/api/v1/findings/{$finding['id']}/answer", ['response' => 'accept', 'note' => 'Agreed'], p11wH($treasurer))
        ->assertOk()->assertJsonPath('finding.status', 'accepted');
    $this->postJson("/api/v1/findings/{$finding['id']}/answer", ['response' => 'accept', 'note' => 'Again'], p11wH($treasurer))
        ->assertStatus(409)->assertJsonPath('error.code', 'finding_answered');
    $closed = $this->postJson("/api/v1/findings/{$finding['id']}/confirm", [], p11wH($pastor))->assertOk()->json('finding');
    expect($closed['status'])->toBe('closed')->and($closed['outcome'])->toBe('applied')->and($closed['answer']['response'])->toBe('accept');
    $sent->refresh();
    expect($sent->answers['cash_book'][0]['fund_tithe'])->toEqual(2500)->and($sent->status)->toBe('submitted')->and($sent->edit_count)->toBe(1);
    expect(SubmissionRevision::withoutGlobalScope('conference')->where('submission_id', $sent->id)->where('action', 'audit_adjustment')->exists())->toBeTrue();

    // October is audited: edits answer 409 period_audited.
    $october = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('starts_on', '2026-10-01')->firstOrFail();
    $this->postJson('/api/v1/audit/periods', ['church_id' => $church->id, 'period_id' => $october->id], p11wH($auditor))->assertCreated();
    $this->postJson('/api/v1/audit/periods', ['church_id' => $church->id, 'period_id' => $october->id], p11wH($auditor))->assertStatus(409)->assertJsonPath('error.code', 'period_audited');
    $this->postJson("/api/v1/submissions/{$sent->id}/edits", ['answers' => $sent->answers, 'changed_paths' => ['cash_book.0.receipt_no'], 'base_version' => $sent->answers_version], p11wH($treasurer))
        ->assertStatus(409)->assertJsonPath('error.code', 'period_audited');
    $show = $this->getJson("/api/v1/submissions/{$sent->id}", p11wH($auditor))->assertOk()->json();
    expect(data_get($show, 'sign_off.audited.by') ?? data_get($show, 'submission.sign_off.audited.by'))->toBe($auditor->name);
});

test('the workspace lists the weeks and their exceptions; the auditor sees a visit list (L309, L310.6)', function () {
    [$church, $treasurer, , $form] = p11wSetup('Workspace Church');
    $sent = p11wSend($treasurer, $form, p11wSabbath('2026-10-31'), [[null, 1, 7000, 0, 0]]);
    $et = $this->makeUser('executive_treasurer');
    $director = $this->makeUser('departmental_director');
    $weekly = $this->getJson("/api/v1/treasury/weekly?church={$church->id}&from=2026-10-01&to=2026-11-30", p11wH($et))->assertOk()->json('data');
    expect($weekly)->toHaveCount(1)->and($weekly[0]['status'])->toBe('sent')->and($weekly[0]['sabbath'])->toBe('2026-10-31')
        ->and($weekly[0]['deposit_slip_missing'])->toBeTrue()->and($weekly[0]['submission_id'])->toBe($sent->id);
    $types = array_column($this->getJson("/api/v1/treasury/exceptions?church={$church->id}&from=2026-10-01&to=2026-11-30", p11wH($et))->assertOk()->json('data'), 'type');
    expect($types)->toContain('slip_missing', 'late_banking');
    $this->getJson('/api/v1/treasury/weekly', p11wH($director))->assertForbidden();
    $this->getJson('/api/v1/treasury/exceptions?type=nonsense', p11wH($et))->assertStatus(422);

    $auditor = $this->makeUser(Access::CHURCH_AUDITOR);
    $this->postJson('/api/v1/auditor-assignments', ['user_id' => $auditor->id, 'church_id' => $church->id, 'starts_on' => '2026-10-01'], p11wH($et))->assertCreated();
    $visits = $this->getJson('/api/v1/audit/churches', p11wH($auditor))->assertOk()->json('data');
    expect($visits[0]['church']['id'])->toBe($church->id)->and($visits[0]['open_exceptions'])->toBeGreaterThanOrEqual(2);
    $this->getJson("/api/v1/audit/churches/{$church->id}/weekly", p11wH($auditor))->assertOk()->assertJsonPath('meta.total', 1);
    $other = p11wIn(fn () => Church::query()->create(['district_id' => $church->district_id, 'name' => 'Not Assigned', 'type' => 'organised']));
    $this->getJson("/api/v1/audit/churches/{$other->id}/weekly", p11wH($auditor))->assertForbidden();
});
