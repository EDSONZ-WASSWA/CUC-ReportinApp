<?php

use App\Exceptions\AppException;
use App\Models\AppNotification;
use App\Models\AuditFinding;
use App\Models\AuditLog;
use App\Models\Church;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Giver;
use App\Models\Period;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\TreasuryWeekTotal;
use App\Models\User;
use App\Services\SubmissionEditService;
use App\Services\SubmissionService;
use App\Services\Treasury\FindingPaths;
use App\Services\Treasury\RollupFill;
use App\Support\Access;
use App\Support\CurrentConference;
use Database\Seeders\ProposedFormsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Phase 11, after the app's first pass: the workspace's shapes (L309), the roll-ups route (L307),
 * slip details on a report, the locked roll-up marker (L307.4, B7), finding paths and corrections
 * on any input field (L310.4), the audit report (L310.6) and findings that name a row by its id
 * (L336.8), closing not applied when that row is gone (L336.9).
 */

function p11kH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p11kIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

/** The church, its treasurer, the district pastor and the published proposal. */
function p11kSetup(string $name): array
{
    $district = test()->district('Makerere');
    $church = p11kIn(fn () => Church::query()->create(['district_id' => $district->id, 'name' => $name, 'type' => 'organised']));
    $treasurer = test()->makeUser(Access::CHURCH_TREASURER);
    p11kIn(fn () => Posting::query()->create([
        'user_id' => $treasurer->id, 'post_type' => Posting::TYPE_CHURCH, 'position' => Posting::CHURCH_TREASURER,
        'district_id' => $district->id, 'church_id' => $church->id, 'status' => 'active', 'starts_on' => now()->subDay()->toDateString(),
    ]));
    $pastor = test()->makeUser('district_pastor', $district);
    p11kIn(fn () => (new ProposedFormsSeeder)->run());
    $form = p11kIn(fn () => Form::query()->where('key', 'church_weekly')->firstOrFail());

    return [$church, $treasurer, $pastor, $form];
}

function p11kSabbath(string $date): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'weekly')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->firstOrFail();
}

/** Draft, save and send a week: rows of [giver, receipt, tithe, sabbath school, divine offering]. */
function p11kSend(User $treasurer, Form $form, Period $period, array $rows, array $notes = []): Submission
{
    return p11kIn(function () use ($treasurer, $form, $period, $rows, $notes) {
        $draft = SubmissionService::draft($treasurer, $form, $period);
        $cash = array_map(fn ($r) => [
            'giver' => $r[0] === null ? ['loose' => true] : ['giver_id' => $r[0]->id], 'receipt_no' => $r[1],
            'fund_tithe' => $r[2], 'fund_sabbath_school' => $r[3], 'fund_divine_offering' => $r[4],
        ], $rows);
        // `cash: []` keeps the declaration's seeded rows (B3).
        SubmissionService::saveDraft($draft, ['cash_book' => $cash, 'cash' => [], 'statement' => ['brought_forward' => 0, 'less_payment' => 0]], [], $treasurer);
        $warnings = array_column(array_filter(SubmissionService::preview($draft->refresh())['violations'], fn ($v) => $v['severity'] === 'warning'), 'id');

        return SubmissionService::submit($draft->refresh(), $treasurer, $warnings, $notes);
    });
}

test('the workspace answers the shapes the contract writes down (L309, L307)', function () {
    Storage::fake('local');
    [$church, $treasurer, $pastor, $form] = p11kSetup('Ledger Church');
    $et = $this->makeUser('executive_treasurer');
    // 7 Nov: tithe 100,000 and a combined group of 10,001 (5,001 remitted, 5,000 local in UGX's units, L319.4); slip, confirmed, received.
    $final = p11kSend($treasurer, $form, p11kSabbath('2026-11-07'), [[null, 1, 100000, 3001, 7000]]);
    $this->post("/api/v1/submissions/{$final->id}/attachments", [
        'file' => UploadedFile::fake()->create('slip.pdf', 20, 'application/pdf'), 'field_key' => 'deposit_slips', 'banking_date' => '2026-11-15', 'amount' => '110000',
    ], p11kH($treasurer))->assertCreated();
    $this->postJson("/api/v1/submissions/{$final->id}/sign-off", [], p11kH($pastor))->assertOk();
    $this->putJson("/api/v1/submissions/{$final->id}/conference-receipt", ['received_by' => 'Cashier', 'date' => '2026-11-15', 'receipt_no' => 'R-0042'], p11kH($et))->assertOk();
    // 14 Nov: sent, not final; one receipt number on two rows, acknowledged with a note.
    $sent = p11kSend($treasurer, $form, p11kSabbath('2026-11-14'), [[null, 2, 50000, 0, 0], [null, 2, 1000, 0, 0]], ['receipts_repeated' => 'one receipt for two envelopes']);
    $nov = 'from=2026-11-01&to=2026-11-30';

    // Gap 1: a slip's details on the report.
    $slip = collect($this->getJson("/api/v1/submissions/{$final->id}", p11kH($pastor))->assertOk()->json('submission.attachments'))->firstWhere('field_key', 'deposit_slips');
    expect($slip)->toMatchArray(['banking_date' => '2026-11-15', 'amount' => '110000.0000', 'currency' => 'UGX']);

    $weekly = collect($this->getJson("/api/v1/treasury/weekly?church={$church->id}&{$nov}", p11kH($et))->assertOk()->json('data'))->keyBy('sabbath');
    expect($weekly['2026-11-07']['status'])->toBe('final')->and($weekly['2026-11-07']['total'])->toBe('110001.0000')
        ->and($weekly['2026-11-14']['status'])->toBe('sent')->and($weekly['2026-11-14']['exceptions'])->toBeGreaterThanOrEqual(2);
    $repeated = $this->getJson("/api/v1/treasury/exceptions?church={$church->id}&{$nov}&type=receipts_repeated", p11kH($et))->assertOk()->json('data');
    expect($repeated)->toHaveCount(1)->and($repeated[0]['detail'])->toBe(['check' => 'receipts_repeated'])
        ->and($repeated[0]['acknowledged_note'])->toBe('one receipt for two envelopes')->and($repeated[0]['submission_id'])->toBe($sent->id);
    $late = $this->getJson("/api/v1/treasury/exceptions?church={$church->id}&{$nov}&type=late_banking,declaration_mismatch", p11kH($et))->assertOk()->json('data');
    expect(array_column($late, 'type'))->toContain('late_banking', 'declaration_mismatch');

    // Gap 3: the ledger by fund and by church.
    $byFund = $this->getJson("/api/v1/treasury/ledger?church={$church->id}&{$nov}", p11kH($et))->assertOk()->json();
    $tithe = collect($byFund['rows'])->firstWhere('fund', 'tithe');
    expect($byFund['by'])->toBe('fund')->and($byFund['months'])->toBe(['2026-11'])->and($tithe['label'])->toBe('Tithe')
        ->and($tithe['months']['2026-11'])->toBe('100000.0000')->and($byFund['totals']['total'])->toBe('110001.0000')
        ->and(array_column($byFund['rows'], 'fund'))->not->toContain('gc_session');
    $byChurch = $this->getJson("/api/v1/treasury/ledger?church={$church->id}&{$nov}&by=church", p11kH($et))->assertOk()->json();
    expect($byChurch['by'])->toBe('church')->and($byChurch['rows'][0]['church']['id'])->toBe($church->id)
        ->and($byChurch['rows'][0]['funds'])->toBe(['tithe' => '100000.0000', 'sabbath_school' => '3001.0000', 'divine_offering' => '7000.0000'])
        ->and($byChurch['rows'][0]['total'])->toBe('110001.0000')->and($byChurch['funds'][0])->toBe(['fund' => 'tithe', 'kind' => 'trust', 'label' => 'Tithe']);
    $this->getJson('/api/v1/treasury/ledger?by=district', p11kH($et))->assertStatus(422);

    // Trust and local; remittances due and received.
    $month = $this->getJson("/api/v1/treasury/trust-local?church={$church->id}&{$nov}", p11kH($et))->assertOk()->json('data.0');
    expect($month)->toMatchArray(['month' => '2026-11', 'trust' => '100000.0000', 'combined_remitted' => '5001.0000', 'combined_local' => '5000.0000',
        'local' => '0.0000', 'remitted' => '105001.0000', 'retained' => '5000.0000', 'total' => '110001.0000']);
    $remit = $this->getJson("/api/v1/treasury/remittances?church={$church->id}&{$nov}", p11kH($et))->assertOk()->json();
    expect($remit['data'][0])->toMatchArray(['month' => '2026-11', 'weeks_final' => 1, 'due' => '105001.0000', 'received_weeks' => 1,
        'received' => '105001.0000', 'outstanding' => '0.0000', 'receipts' => ['R-0042']])
        ->and($remit['totals']['due'])->toBe('105001.0000')->and($remit['meta']['total'])->toBe(1);

    // The reconciliation of one church: sent weeks count too.
    $this->getJson("/api/v1/treasury/reconciliation?{$nov}", p11kH($et))->assertStatus(422);
    $weeks = collect($this->getJson("/api/v1/treasury/reconciliation?church={$church->id}&{$nov}", p11kH($et))->assertOk()->json('data'))->keyBy('sabbath');
    expect($weeks['2026-11-07'])->toMatchArray(['status' => 'final', 'cash_book' => '110001.0000', 'declaration' => '0.0000', 'slips' => '110000.0000',
        'slips_count' => 1, 'cash_book_less_declaration' => '110001.0000', 'declaration_less_slips' => '-110000.0000', 'cash_book_less_slips' => '1.0000'])
        ->and($weeks['2026-11-14']['cash_book'])->toBe('51000.0000');

    // The roll-ups route as the contract writes it: fund lines, then the group line.
    $roll = $this->getJson("/api/v1/treasury/rollups?church={$church->id}&{$nov}", p11kH($et))->assertOk()->json();
    $lines = collect($roll['data'][0]['totals']);
    expect($roll['data'][0])->toMatchArray(['period' => '2026-11', 'from' => '2026-11-01', 'to' => '2026-11-30', 'church_id' => $church->id, 'weeks_final' => 1, 'weeks_expected' => 4])
        ->and($lines->firstWhere('fund', 'tithe'))->toBe(['line' => 'fund', 'fund' => 'tithe', 'kind' => 'trust', 'group' => null, 'label' => 'Tithe',
            'amount' => '100000.0000', 'remitted' => '100000.0000', 'local' => '0.0000', 'currency' => 'UGX'])
        ->and($lines->last())->toMatchArray(['line' => 'group', 'fund' => 'combined_offering', 'label' => 'Combined Offerings', 'remitted' => '5001.0000'])
        ->and($roll['currency_totals'])->toBe(['UGX' => '110001.0000']);
    $byWeek = $this->getJson("/api/v1/treasury/rollups?church={$church->id}&{$nov}&by=week&fund=tithe", p11kH($et))->assertOk()->json('data');
    expect(array_column($byWeek, 'period'))->toBe(['2026-11-07', '2026-11-14', '2026-11-21', '2026-11-28'])
        ->and($byWeek[0]['from'])->toBe('2026-11-01')->and($byWeek[0]['totals'])->toHaveCount(1)->and($byWeek[1]['totals'])->toBe([]);

    // The statement for November, in JSON, PDF and Excel; a weekly period is refused.
    $november = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('starts_on', '2026-11-01')->firstOrFail();
    $statement = $this->getJson("/api/v1/treasury/statements?church={$church->id}&period={$november->id}", p11kH($et))->assertOk()->json();
    expect($statement['weeks'])->toHaveCount(1)->and($statement['weeks'][0])->toMatchArray(['sabbath' => '2026-11-07', 'total' => '110001.0000',
        'remitted' => '105001.0000', 'retained' => '5000.0000', 'receipt_no' => 'R-0042'])
        ->and($statement['totals']['received'])->toBe('105001.0000')->and($statement['meta']['weeks_expected'])->toBe(4)
        ->and($statement['document']['tables'][0]['head'][0])->toBe('Sabbath');
    $this->get("/api/v1/treasury/statements.pdf?church={$church->id}&period={$november->id}", p11kH($et))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("/api/v1/treasury/statements.xlsx?church={$church->id}&period={$november->id}", p11kH($et))->assertOk();
    $this->getJson("/api/v1/treasury/statements?church={$church->id}&period=".p11kSabbath('2026-11-07')->id, p11kH($et))->assertStatus(422);

    // Trends against the same month a year before.
    p11kIn(function () use ($church, $final) {
        $copy = $final->replicate(['alive_key', 'subject_key', 'reference_no']);
        $copy->period_id = p11kSabbath('2026-10-03')->id;
        $copy->save();
        TreasuryWeekTotal::query()->create(['church_id' => $church->id, 'district_id' => $church->district_id, 'submission_id' => $copy->id,
            'revision_version' => 1, 'sabbath_on' => '2025-11-08', 'line' => 'fund', 'fund_key' => 'tithe', 'kind' => 'trust',
            'amount' => '80000', 'remitted' => '80000', 'retained' => 0, 'currency_code' => 'UGX', 'is_final' => true]);
    });
    $trend = collect($this->getJson("/api/v1/treasury/trends?church={$church->id}&{$nov}", p11kH($et))->assertOk()->json('data'))->firstWhere('fund', 'tithe');
    expect($trend)->toMatchArray(['period' => '2026-11', 'amount' => '100000.0000', 'previous' => '80000.0000', 'change' => '20000.0000', 'change_pct' => '25.00']);

    $this->getJson('/api/v1/treasury/trust-local', p11kH($this->makeUser('departmental_director')))->assertForbidden();
});

test('finding paths are 0-based and checked; a correction may name any input field (L310.4)', function () {
    [$church, $treasurer, , $form] = p11kSetup('Paths Church');
    $et = $this->makeUser('executive_treasurer');
    $auditor = $this->makeUser(Access::CHURCH_AUDITOR);
    $this->postJson('/api/v1/auditor-assignments', ['user_id' => $auditor->id, 'church_id' => $church->id, 'starts_on' => '2026-10-01'], p11kH($et))->assertCreated();
    $sent = p11kSend($treasurer, $form, p11kSabbath('2026-11-14'), [[null, 7, 5000, 0, 0], [null, 8, 6000, 0, 0]]);
    $raise = fn (array $body) => $this->postJson("/api/v1/submissions/{$sent->id}/findings", ['note' => 'Checked at the visit'] + $body, p11kH($auditor));

    $raise(['path' => 'cash_book.2'])->assertStatus(422)->assertJsonPath('error.details.field', 'path');
    $raise(['path' => 'cash_book.1'])->assertCreated()->assertJsonPath('finding.path', 'cash_book.1');
    $raise(['path' => 'nowhere.thing'])->assertStatus(422)->assertJsonPath('error.details.field', 'path');
    $finding = $raise(['correction' => ['path' => 'cash_book.1.fund_tithe', 'value' => 6500]])->assertCreated()->json('finding');
    expect($finding['correction']['old'])->toEqual(6000)->and($finding['path'])->toBe('cash_book.1.fund_tithe');
    // Any input field: a statement row, a declaration quantity; never a calculated, seeded or unknown one.
    $raise(['correction' => ['path' => 'statement.less_payment', 'value' => 500]])->assertCreated();
    $raise(['correction' => ['path' => 'cash.0.qty', 'value' => 3]])->assertCreated();
    $raise(['correction' => ['path' => 'statement.balance_end', 'value' => 1]])->assertStatus(422)->assertJsonPath('error.details.field', 'correction.path');
    $raise(['correction' => ['path' => 'cash.0.denomination', 'value' => 1]])->assertStatus(422)->assertJsonPath('error.details.field', 'correction.path');
    $raise(['correction' => ['path' => 'cash_book.0.fund_tithe', 'value' => 'a lot']])->assertStatus(422)->assertJsonPath('error.details.field', 'correction.value');
    $raise(['correction' => ['path' => 'cash_book.0.receipt_no', 'value' => 7.5]])->assertStatus(422)->assertJsonPath('error.details.field', 'correction.value');
    // A giver cell: a giver of this church, or loose cash; another church's giver is refused.
    $elsewhere = p11kIn(fn () => Church::query()->create(['district_id' => $church->district_id, 'name' => 'Elsewhere', 'type' => 'organised']));
    $stranger = p11kIn(fn () => Giver::query()->create(['conference_id' => $church->conference_id, 'church_id' => $elsewhere->id, 'name' => 'Okello Peter',
        'name_normalised' => Giver::normalise('Okello Peter'), 'gender' => 'M', 'notice_version' => 1, 'informed_at' => now(), 'added_by' => $treasurer->id]));
    $raise(['correction' => ['path' => 'cash_book.0.giver', 'value' => ['giver_id' => $stranger->id]]])->assertStatus(422)->assertJsonPath('error.code', 'giver_not_in_church');
    $raise(['correction' => ['path' => 'cash_book.0.giver', 'value' => ['loose' => true]]])->assertCreated();
});

test('a correction may name a table row (section.row) or a matrix cell (section.row.column), checked against the version (L310.4)', function () {
    $definition = ['sections' => [
        ['key' => 'st', 'layout' => 'table', 'rows' => [
            ['key' => 'paid', 'label' => ['en' => 'Less Payment'], 'type' => 'currency'],
            ['type' => 'heading', 'label' => ['en' => 'Break Down']],
            ['key' => 'balance', 'label' => ['en' => 'Balance'], 'type' => 'calculated', 'calc' => '$paid'],
            ['key' => 'fixed', 'label' => ['en' => 'Fixed'], 'type' => 'currency', 'read_only' => true],
        ]],
        ['key' => 'mx', 'layout' => 'matrix',
            'columns' => [['key' => 'm1', 'type' => 'currency'], ['key' => 'all', 'type' => 'calculated', 'calc' => '$m1']],
            'rows' => [
                ['key' => 'tithe', 'label' => ['en' => 'Tithe']],
                ['type' => 'heading', 'label' => ['en' => 'Offerings']],
                ['key' => 'sum', 'label' => ['en' => 'Total'], 'type' => 'calculated', 'calc' => '$tithe'],
                ['key' => 'locked', 'label' => ['en' => 'Locked'], 'read_only' => true],
            ]],
    ]];
    $answers = ['st' => ['paid' => 500], 'mx' => ['tithe' => ['m1' => 100]]];

    // A table row: the row is the cell; an input row only; nothing below a row.
    expect(FindingPaths::inputCell($definition, $answers, 'st.paid'))->toMatchArray(['key' => 'paid', 'type' => 'currency'])
        ->and(FindingPaths::exists($definition, $answers, 'st.balance'))->toBeTrue()
        ->and(FindingPaths::inputCell($definition, $answers, 'st.balance'))->toBeNull()
        ->and(FindingPaths::inputCell($definition, $answers, 'st.fixed'))->toBeNull()
        ->and(FindingPaths::exists($definition, $answers, 'st.paid.value'))->toBeFalse()
        ->and(FindingPaths::exists($definition, $answers, 'st.nothing'))->toBeFalse();

    // A matrix cell: row and column of the version; neither may be calculated or read-only.
    expect(FindingPaths::inputCell($definition, $answers, 'mx.tithe.m1'))->toMatchArray(['key' => 'm1', 'type' => 'currency'])
        ->and(FindingPaths::exists($definition, $answers, 'mx.tithe'))->toBeTrue()
        ->and(FindingPaths::inputCell($definition, $answers, 'mx.tithe'))->toBeNull()
        ->and(FindingPaths::inputCell($definition, $answers, 'mx.tithe.all'))->toBeNull()
        ->and(FindingPaths::inputCell($definition, $answers, 'mx.sum.m1'))->toBeNull()
        ->and(FindingPaths::inputCell($definition, $answers, 'mx.locked.m1'))->toBeNull()
        ->and(FindingPaths::exists($definition, $answers, 'mx.tithe.m2'))->toBeFalse()
        ->and(FindingPaths::exists($definition, $answers, 'mx.nobody.m1'))->toBeFalse()
        ->and(FindingPaths::exists($definition, $answers, 'mx.tithe.m1.more'))->toBeFalse();
});

test('a locked roll-up field: a typed value is ignored with a warning on a draft and refused in an edit (L307.4, B7)', function () {
    [$church, $treasurer, , $form] = p11kSetup('Locked Church');
    $quarter = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();
    $week = p11kSend($treasurer, $form, p11kSabbath('2026-11-07'), [[null, 1, 10, 0, 0]]);
    $definition = ['sections' => [['key' => 'tithe', 'layout' => 'church_table', 'columns' => [
        ['key' => 'm2_received', 'type' => 'currency', 'rollup' => ['fund' => 'tithe', 'measure' => 'total', 'part' => 'month_2']],
        ['key' => 'note', 'type' => 'text'],
    ]]]];
    $church->forceFill(['treasury_live_from' => '2026-10-01'])->save();
    p11kIn(fn () => TreasuryWeekTotal::query()->create([
        'church_id' => $church->id, 'district_id' => $church->district_id, 'submission_id' => $week->id,
        'revision_version' => 1, 'sabbath_on' => '2026-11-07', 'line' => 'fund', 'fund_key' => 'tithe', 'kind' => 'trust',
        'amount' => '1250', 'remitted' => '1250', 'retained' => 0, 'currency_code' => 'UGX', 'is_final' => true,
    ]));
    $saved = new Submission(['conference_id' => $church->conference_id, 'district_id' => $church->district_id]);
    $saved->setRelation('period', $quarter);
    $saved->setRelation('formVersion', (new FormVersion)->forceFill(['definition' => $definition]));
    $saved->answers = ['tithe' => ['church_1' => ['_church_id' => $church->id, 'm2_received' => 1250.0, 'note' => 'x']]];

    $ignored = p11kIn(fn () => RollupFill::ignored($saved, ['tithe' => ['church_1' => ['m2_received' => 900, 'note' => 'y']]], null));
    expect($ignored)->toBe([['path' => 'tithe.church_1.m2_received', 'typed' => 900, 'value' => '1250.0000']]);
    // The figure the server kept, sent back, is no warning; a save that names other paths is none either.
    expect(p11kIn(fn () => RollupFill::ignored($saved, ['tithe' => ['church_1' => ['m2_received' => 1250]]], null)))->toBe([])
        ->and(p11kIn(fn () => RollupFill::ignored($saved, ['tithe' => ['church_1' => ['m2_received' => 900]]], ['tithe.church_1.note'])))->toBe([]);

    $refused = fn (array $paths) => p11kIn(function () use ($saved, $definition, $paths) {
        try {
            RollupFill::assertNotLocked($saved, $definition, $paths);

            return null;
        } catch (AppException $e) {
            return [$e->status, $e->errorCode, $e->details];
        }
    });
    expect($refused(['tithe.church_1.m2_received']))->toBe([422, 'rollup_locked', ['paths' => ['tithe.church_1.m2_received']]])
        ->and($refused(['tithe.church_1']))->toBe([422, 'rollup_locked', ['paths' => ['tithe.church_1.m2_received']]])
        ->and($refused(['tithe.church_1.note']))->toBeNull();
});

test('the audit report prints a church\'s period for its auditor and the workspace only (L310.6)', function () {
    [$church, $treasurer, , $form] = p11kSetup('Report Church');
    $et = $this->makeUser('executive_treasurer');
    $auditor = $this->makeUser(Access::CHURCH_AUDITOR);
    $stranger = $this->makeUser(Access::CHURCH_AUDITOR);
    $this->postJson('/api/v1/auditor-assignments', ['user_id' => $auditor->id, 'church_id' => $church->id, 'starts_on' => '2026-10-01'], p11kH($et))->assertCreated();
    $sent = p11kSend($treasurer, $form, p11kSabbath('2026-11-07'), [[null, 1, 5000, 0, 0]]);
    $this->postJson("/api/v1/submissions/{$sent->id}/findings", ['note' => 'Receipt book not seen', 'path' => 'cash_book.0.receipt_no'], p11kH($auditor))->assertCreated();
    $november = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('starts_on', '2026-11-01')->firstOrFail();
    $url = "/api/v1/audit/churches/{$church->id}/report.pdf?period={$november->id}";

    $this->get($url, p11kH($auditor))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get($url, p11kH($et))->assertOk();
    $this->get($url, p11kH($stranger))->assertForbidden();
    $this->get("/api/v1/audit/churches/{$church->id}/report.pdf?period=".p11kSabbath('2026-11-07')->id, p11kH($auditor))->assertStatus(422);
    $entry = AuditLog::withoutGlobalScope('conference')->where('action', 'audit.report')->latest('id')->firstOrFail();
    expect($entry->meta)->toMatchArray(['period_id' => $november->id, 'findings' => 1]);
});

/** L336.8: a giver of the church. */
function p336fGiver(Church $church, User $treasurer, string $name): Giver
{
    return p11kIn(fn () => Giver::query()->create(['conference_id' => $church->conference_id, 'church_id' => $church->id, 'name' => $name,
        'name_normalised' => Giver::normalise($name), 'gender' => 'F', 'notice_version' => 1, 'informed_at' => now(), 'added_by' => $treasurer->id]));
}

/** L336.8: the church's auditor, assigned by the executive treasurer. */
function p336fAuditor(Church $church): User
{
    $et = test()->makeUser('executive_treasurer');
    $auditor = test()->makeUser(Access::CHURCH_AUDITOR);
    test()->postJson('/api/v1/auditor-assignments', ['user_id' => $auditor->id, 'church_id' => $church->id, 'starts_on' => '2026-10-01'], p11kH($et))->assertCreated();

    return $auditor;
}

/** L336.8: the treasurer removes one row of a sent week by its id, acknowledging the dry run's warnings. */
function p336fRemove(User $treasurer, Submission $sent, string $id): void
{
    $sent->refresh();
    $answers = $sent->answers;
    $answers['cash_book'] = array_values(array_filter($answers['cash_book'], fn ($row, $key) => is_int($key) && ($row['_row'] ?? null) !== $id, ARRAY_FILTER_USE_BOTH));
    $body = ['answers' => $answers, 'changed_paths' => ["cash_book.~{$id}"], 'base_version' => $sent->answers_version];
    $preview = test()->postJson("/api/v1/submissions/{$sent->id}/edits", $body + ['dry_run' => true], p11kH($treasurer))->assertOk()->json();
    test()->postJson("/api/v1/submissions/{$sent->id}/edits", $body + ['acknowledged_warnings' => array_column($preview['warnings'], 'id')], p11kH($treasurer))->assertOk();
}

/** L337.7: the treasurer changes one cell of a sent week, named by its row's id, acknowledging the dry run's warnings. */
function p337Edit(User $treasurer, Submission $sent, string $path, mixed $value): void
{
    $sent->refresh();
    $answers = $sent->answers;
    data_set($answers, (string) SubmissionService::resolvePath($answers, $path), $value);
    $body = ['answers' => $answers, 'changed_paths' => [$path], 'base_version' => $sent->answers_version];
    $preview = test()->postJson("/api/v1/submissions/{$sent->id}/edits", $body + ['dry_run' => true], p11kH($treasurer))->assertOk()->json();
    test()->postJson("/api/v1/submissions/{$sent->id}/edits", $body + ['acknowledged_warnings' => array_column($preview['warnings'], 'id')], p11kH($treasurer))->assertOk();
}

test('a finding raised by a row\'s place is stored by the row\'s id and shown at its place; after an earlier row is removed the correction lands on the same giver (L336.8)', function () {
    [$church, $treasurer, $pastor, $form] = p11kSetup('Rows Church');
    $auditor = p336fAuditor($church);
    $nakato = p336fGiver($church, $treasurer, 'Nakato Sarah');
    $mukasa = p336fGiver($church, $treasurer, 'Mukasa Ruth');
    $sent = p11kSend($treasurer, $form, p11kSabbath('2026-11-14'), [[null, 7, 5000, 0, 0], [$nakato, 8, 6000, 0, 0], [$mukasa, 9, 6000, 0, 0]]);
    $ids = array_column($sent->answers['cash_book'], '_row');
    expect($ids)->toHaveCount(3);
    $raise = fn (array $body) => $this->postJson("/api/v1/submissions/{$sent->id}/findings", ['note' => 'Checked at the visit'] + $body, p11kH($auditor));

    // Raised by place (as the auditor's screen sends it), stored by id, answered by place.
    $finding = $raise(['correction' => ['path' => 'cash_book.1.fund_tithe', 'value' => 6500]])->assertCreated()->json('finding');
    expect($finding['path'])->toBe('cash_book.1.fund_tithe')->and($finding['correction']['path'])->toBe('cash_book.1.fund_tithe')
        ->and($finding['row_removed'])->toBeFalse();
    $stored = DB::table('audit_findings')->where('id', $finding['id'])->first(['path', 'correction']);
    expect($stored->path)->toBe("cash_book.~{$ids[1]}.fund_tithe")
        ->and(json_decode((string) $stored->correction, true)['path'])->toBe("cash_book.~{$ids[1]}.fund_tithe");
    // A row named by its id is taken too; an id the report does not hold is refused.
    $byId = $raise(['path' => "cash_book.~{$ids[2]}"])->assertCreated()->json('finding');
    expect($byId['path'])->toBe('cash_book.2')->and(DB::table('audit_findings')->where('id', $byId['id'])->value('path'))->toBe("cash_book.~{$ids[2]}");
    $raise(['path' => 'cash_book.~zzzzzzzzzz'])->assertStatus(422)->assertJsonPath('error.details.field', 'path');
    $raise(['correction' => ['path' => 'cash_book.~zzzzzzzzzz.fund_tithe', 'value' => 1]])->assertStatus(422)->assertJsonPath('error.details.field', 'correction.path');

    // The treasurer removes the first row: Nakato's row is now the first, Mukasa's the second.
    p336fRemove($treasurer, $sent, $ids[0]);
    $listed = collect($this->getJson("/api/v1/submissions/{$sent->id}/findings", p11kH($pastor))->assertOk()->json('data'))->keyBy('id');
    expect($listed[$finding['id']]['path'])->toBe('cash_book.0.fund_tithe')->and($listed[$finding['id']]['correction']['path'])->toBe('cash_book.0.fund_tithe')
        ->and($listed[$finding['id']]['row_removed'])->toBeFalse()->and($listed[$byId['id']]['path'])->toBe('cash_book.1');

    // L337.7: a screen loaded before the edit sends what it saw at place 0 (the loose row's 5,000); that cell
    // now holds Nakato's 6,000, so the raise is refused and nothing is raised. The same value is taken, by place
    // or by id, a number by its value and a giver cell by its keys.
    $count = DB::table('audit_findings')->where('submission_id', $sent->id)->count();
    $raise(['correction' => ['path' => 'cash_book.0.fund_tithe', 'value' => 4000, 'old' => 5000]])->assertStatus(409)->assertJsonPath('error.code', 'correction_stale');
    $raise(['correction' => ['path' => "cash_book.~{$ids[1]}.fund_tithe", 'value' => 4000, 'old' => null]])->assertStatus(409)->assertJsonPath('error.code', 'correction_stale');
    expect(DB::table('audit_findings')->where('submission_id', $sent->id)->count())->toBe($count);
    $raise(['correction' => ['path' => "cash_book.~{$ids[2]}.fund_tithe", 'value' => 6100, 'old' => 6000.0]])->assertCreated();
    $seen = array_reverse((array) $sent->refresh()->answers['cash_book'][0]['giver'], true);
    $raise(['correction' => ['path' => 'cash_book.0.giver', 'value' => ['loose' => true], 'old' => $seen]])->assertCreated();

    // Accepted and confirmed: Nakato's tithe is corrected, never Mukasa's (who now holds the old place).
    $this->postJson("/api/v1/findings/{$finding['id']}/answer", ['response' => 'accept', 'note' => 'Agreed'], p11kH($treasurer))->assertOk();
    $closed = $this->postJson("/api/v1/findings/{$finding['id']}/confirm", [], p11kH($pastor))->assertOk()->json('finding');
    expect($closed['outcome'])->toBe('applied')->and($closed['correction']['path'])->toBe('cash_book.0.fund_tithe');
    $rows = collect($sent->refresh()->answers['cash_book'])->filter(fn ($row, $key) => is_int($key))->keyBy('_row');
    expect($rows)->toHaveCount(2)
        ->and(data_get($rows[$ids[1]], 'giver.giver_id'))->toBe($nakato->id)->and($rows[$ids[1]]['fund_tithe'])->toEqual(6500)
        ->and(data_get($rows[$ids[2]], 'giver.giver_id'))->toBe($mukasa->id)->and($rows[$ids[2]]['fund_tithe'])->toEqual(6000);
});

test('a confirmed correction whose row was removed closes not applied with the reason row_removed, writes nothing and tells the auditor so (L336.8, L336.9)', function () {
    [$church, $treasurer, $pastor, $form] = p11kSetup('Removed Row Church');
    $auditor = p336fAuditor($church);
    $sent = p11kSend($treasurer, $form, p11kSabbath('2026-11-14'), [[null, 7, 5000, 0, 0], [null, 8, 6000, 0, 0]]);
    $ids = array_column($sent->answers['cash_book'], '_row');
    $finding = $this->postJson("/api/v1/submissions/{$sent->id}/findings", ['note' => 'Envelope says 6,500', 'correction' => ['path' => 'cash_book.1.fund_tithe', 'value' => 6500]], p11kH($auditor))
        ->assertCreated()->json('finding');
    expect($finding['outcome_reason'])->toBeNull();

    // The treasurer removes the named row, then accepts; the pastor's confirmation closes it, not applied.
    p336fRemove($treasurer, $sent, $ids[1]);
    $this->postJson("/api/v1/findings/{$finding['id']}/answer", ['response' => 'accept', 'note' => 'Agreed'], p11kH($treasurer))->assertOk();
    $sent->refresh();
    $version = $sent->answers_version;
    $revisions = DB::table('submission_revisions')->where('submission_id', $sent->id)->count();
    $closed = $this->postJson("/api/v1/findings/{$finding['id']}/confirm", ['note' => 'The row is gone'], p11kH($pastor))->assertOk()->json('finding');
    expect($closed)->toMatchArray(['status' => 'closed', 'outcome' => 'not_applied', 'outcome_reason' => 'row_removed', 'row_removed' => true, 'revision' => null])
        ->and($closed['path'])->toBe("cash_book.~{$ids[1]}.fund_tithe")->and($closed['confirmed']['note'])->toBe('The row is gone');
    // Nothing is written to the report.
    expect($sent->refresh()->answers_version)->toBe($version)->and($sent->edit_count)->toBe(1)
        ->and(array_column(array_filter($sent->answers['cash_book'], 'is_int', ARRAY_FILTER_USE_KEY), 'fund_tithe'))->toEqual([5000])
        ->and(DB::table('submission_revisions')->where('submission_id', $sent->id)->count())->toBe($revisions)
        ->and(DB::table('audit_findings')->where('id', $finding['id'])->value('outcome_reason'))->toBe('row_removed');
    expect(AuditLog::withoutGlobalScope('conference')->where('action', 'finding.confirm')->latest('id')->firstOrFail()->meta)
        ->toMatchArray(['finding_id' => $finding['id'], 'applied' => false, 'reason' => 'row_removed']);
    $this->postJson("/api/v1/findings/{$finding['id']}/confirm", [], p11kH($pastor))->assertStatus(409)->assertJsonPath('error.code', 'finding_not_answered');

    // The auditor (and the treasurer) get finding_closed, saying the row was removed; the reference and the name are filled.
    $notice = fn (User $to) => AppNotification::withoutGlobalScope('conference')->where('user_id', $to->id)->where('type', 'finding_closed')->latest('id')->first();
    expect($notice($auditor)->body)->toBe(__('cuc.notifications.finding_closed.body', ['name' => $pastor->name, 'outcome' => __('cuc.treasury.outcome_row_removed')]))
        ->and($notice($auditor)->body)->toContain('the row it named was removed from the report')
        ->and($notice($auditor)->title)->toBe(__('cuc.notifications.finding_closed.title', ['reference' => (string) $sent->reference_no]))
        ->and($notice($auditor)->title)->not->toContain(':reference')
        ->and($notice($auditor)->data)->toMatchArray(['submission_id' => $sent->id, 'finding_id' => $finding['id']])
        ->and($notice($treasurer)?->body)->toBe($notice($auditor)->body);

    // Listed with its id path and flagged; printed with the row's place as removed.
    $listed = collect($this->getJson("/api/v1/submissions/{$sent->id}/findings", p11kH($pastor))->assertOk()->json('data'))->firstWhere('id', $finding['id']);
    expect($listed['row_removed'])->toBeTrue()->and($listed['outcome_reason'])->toBe('row_removed')
        ->and($listed['path'])->toBe("cash_book.~{$ids[1]}.fund_tithe")->and($listed['correction']['path'])->toBe("cash_book.~{$ids[1]}.fund_tithe");
    expect(FindingPaths::printed($sent->answers, "cash_book.~{$ids[1]}.fund_tithe", __('cuc.treasury.row_removed')))->toBe('cash_book.(removed row).fund_tithe')
        ->and(FindingPaths::printed($sent->answers, "cash_book.~{$ids[0]}.fund_tithe", '-'))->toBe('cash_book.0.fund_tithe')
        ->and(FindingPaths::printed($sent->answers, 'statement.less_payment', '-'))->toBe('statement.less_payment');
    // The adjustment itself still refuses a row it cannot find, writing nothing.
    $code = p11kIn(function () use ($sent, $pastor, $finding, $ids) {
        try {
            SubmissionEditService::auditAdjustment($sent, $pastor, (int) $finding['id'], "cash_book.~{$ids[1]}.fund_tithe", 6500);

            return null;
        } catch (AppException $e) {
            return [$e->status, $e->errorCode];
        }
    });
    expect($code)->toBe([409, 'finding_row_removed'])->and($sent->refresh()->answers_version)->toBe($version);
});

test('a finding whose row was removed keeps its period from the Audited mark until it is confirmed closed; then the period is marked (L336.9, L310.5)', function () {
    Storage::fake('local');
    [$church, $treasurer, $pastor, $form] = p11kSetup('Mark Church');
    $auditor = p336fAuditor($church);
    // October: a period that has ended on the tests' day (15 November).
    $sent = p11kSend($treasurer, $form, p11kSabbath('2026-10-31'), [[null, 7, 5000, 0, 0], [null, 8, 6000, 0, 0]]);
    $ids = array_column($sent->answers['cash_book'], '_row');
    $finding = $this->postJson("/api/v1/submissions/{$sent->id}/findings", ['note' => 'Envelope says 6,500', 'correction' => ['path' => 'cash_book.1.fund_tithe', 'value' => 6500]], p11kH($auditor))
        ->assertCreated()->json('finding.id');
    p336fRemove($treasurer, $sent, $ids[1]);
    $this->postJson("/api/v1/findings/{$finding}/answer", ['response' => 'accept', 'note' => 'Agreed'], p11kH($treasurer))->assertOk();
    // The week is final: its slip, then the pastor's sign-off.
    $this->post("/api/v1/submissions/{$sent->id}/attachments", [
        'file' => UploadedFile::fake()->create('slip.pdf', 20, 'application/pdf'), 'field_key' => 'deposit_slips', 'banking_date' => '2026-11-02', 'amount' => '5000',
    ], p11kH($treasurer))->assertCreated();
    $this->postJson("/api/v1/submissions/{$sent->id}/sign-off", [], p11kH($pastor))->assertOk();
    $october = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('starts_on', '2026-10-01')->firstOrFail();
    $mark = fn () => $this->postJson('/api/v1/audit/periods', ['church_id' => $church->id, 'period_id' => $october->id], p11kH($auditor));

    $mark()->assertStatus(409)->assertJsonPath('error.code', 'findings_open')->assertJsonPath('error.details.finding_ids', [$finding]);
    $this->postJson("/api/v1/findings/{$finding}/confirm", [], p11kH($pastor))->assertOk()
        ->assertJsonPath('finding.status', 'closed')->assertJsonPath('finding.outcome_reason', 'row_removed');
    $mark()->assertCreated();
});

test('migration 200009 names the row of a finding stored by its place, read from its report\'s rows now; run again it changes nothing (L336.8)', function () {
    [$church, $treasurer, , $form] = p11kSetup('Stored Paths Church');
    $auditor = p336fAuditor($church);
    $sent = p11kSend($treasurer, $form, p11kSabbath('2026-11-14'), [[null, 7, 5000, 0, 0], [null, 8, 6000, 0, 0]]);
    $ids = array_column($sent->answers['cash_book'], '_row');
    $raise = fn (array $body) => $this->postJson("/api/v1/submissions/{$sent->id}/findings", ['note' => 'Checked at the visit'] + $body, p11kH($auditor))->assertCreated()->json('finding.id');
    $cell = $raise(['correction' => ['path' => 'cash_book.1.fund_tithe', 'value' => 6500]]);
    $row = $raise(['path' => 'cash_book.0']);
    $statement = $raise(['correction' => ['path' => 'statement.less_payment', 'value' => 500]]);
    $gone = $raise(['path' => 'cash_book.1']);
    // As findings were stored before L336.8: by place (and one place the report no longer holds).
    DB::table('audit_findings')->where('id', $cell)->update(['path' => 'cash_book.1.fund_tithe', 'correction' => json_encode(['path' => 'cash_book.1.fund_tithe', 'old' => 6000, 'new' => 6500])]);
    DB::table('audit_findings')->where('id', $row)->update(['path' => 'cash_book.0']);
    DB::table('audit_findings')->where('id', $gone)->update(['path' => 'cash_book.5']);
    DB::table('audit_findings')->where('id', $row)->update(['status' => AuditFinding::DISPUTED]);
    $read = fn () => DB::table('audit_findings')->whereIn('id', [$cell, $row, $statement, $gone])->orderBy('id')
        ->get(['id', 'path', 'correction', 'status', 'updated_at', 'note'])->keyBy('id')->map(fn ($r) => (array) $r)->all();
    $before = $read();
    $audits = DB::table('audit_logs')->count();
    $answers = DB::table('submissions')->where('id', $sent->id)->first(['answers', 'answers_version', 'updated_at']);

    $migration = require database_path('migrations/2026_12_30_200009_name_finding_rows.php');
    $migration->up();
    $after = $read();

    expect($after[$cell]['path'])->toBe("cash_book.~{$ids[1]}.fund_tithe")
        ->and(json_decode((string) $after[$cell]['correction'], true))->toBe(['path' => "cash_book.~{$ids[1]}.fund_tithe", 'old' => 6000, 'new' => 6500])
        ->and($after[$row]['path'])->toBe("cash_book.~{$ids[0]}")->and($after[$row]['correction'])->toBeNull()
        ->and($after[$statement])->toBe($before[$statement])
        ->and($after[$gone])->toBe($before[$gone]);
    foreach ([$cell, $row] as $id) {
        expect($after[$id]['status'])->toBe($before[$id]['status'])->and($after[$id]['updated_at'])->toBe($before[$id]['updated_at'])
            ->and($after[$id]['note'])->toBe($before[$id]['note']);
    }
    expect(DB::table('audit_logs')->count())->toBe($audits)
        ->and(DB::table('submissions')->where('id', $sent->id)->first(['answers', 'answers_version', 'updated_at']))->toEqual($answers);
    // The converted finding is answered at its place as before.
    expect(collect($this->getJson("/api/v1/submissions/{$sent->id}/findings", p11kH($auditor))->assertOk()->json('data'))->firstWhere('id', $cell)['path'])
        ->toBe('cash_book.1.fund_tithe');

    // Run again: nothing changes.
    (require database_path('migrations/2026_12_30_200009_name_finding_rows.php'))->up();
    expect($read())->toBe($after);

    // The frozen rules name a row inside a block too, as FindingPaths does.
    $definition = ['sections' => [['key' => 'church', 'layout' => 'blocks', 'block_sections' => [
        ['key' => 'items', 'layout' => 'repeating_table', 'columns' => [['key' => 'name', 'type' => 'text']]],
        ['key' => 'notes', 'layout' => 'fields', 'fields' => [['key' => 'text', 'type' => 'text']]],
    ]]]];
    $blockAnswers = ['church' => ['church_1' => ['items' => [['_row' => 'blockrow01', 'name' => 'Chairs'], ['name' => 'No id']], 'notes' => ['text' => 'x']]]];
    $frozen = fn (string $path) => (fn () => $this->byId($definition['sections'], $blockAnswers, $path))->call($migration);
    foreach (['church.church_1.items.0.name' => 'church.church_1.items.~blockrow01.name', 'church.church_1.items.1.name' => 'church.church_1.items.1.name',
        'church.church_1.notes.text' => 'church.church_1.notes.text', 'church.church_1.items.~blockrow01' => 'church.church_1.items.~blockrow01'] as $path => $named) {
        expect($frozen($path))->toBe($named)->and(FindingPaths::byId($definition, $blockAnswers, $path))->toBe($named);
    }
});

test('migration 200009 keeps by place a correction whose cell changed and a finding whose report was edited after it, and converts the rest (L337.7)', function () {
    [$church, $treasurer, , $form] = p11kSetup('Edited Paths Church');
    $auditor = p336fAuditor($church);
    $sent = p11kSend($treasurer, $form, p11kSabbath('2026-11-14'), [[null, 7, 5000, 0, 0], [null, 8, 6000, 0, 0], [null, 9, 7000, 0, 0]]);
    $ids = array_column($sent->answers['cash_book'], '_row');
    $raise = fn (array $body) => $this->postJson("/api/v1/submissions/{$sent->id}/findings", ['note' => 'Checked at the visit'] + $body, p11kH($auditor))->assertCreated()->json('finding.id');
    $held = $raise(['correction' => ['path' => 'cash_book.1.fund_tithe', 'value' => 6500]]);
    $changed = $raise(['correction' => ['path' => 'cash_book.0.fund_tithe', 'value' => 4000]]);
    $before = $raise(['path' => 'cash_book.2']);
    // The treasurer then changes the first row's tithe; one more finding is raised after that.
    p337Edit($treasurer, $sent, "cash_book.~{$ids[0]}.fund_tithe", 5500);
    $after = $raise(['path' => 'cash_book.2.receipt_no']);
    $edit = DB::table('submission_revisions')->where('submission_id', $sent->id)->where('action', 'edit')->value('id');
    expect($edit)->not->toBeNull();
    // As stored before L336.8, by place: three findings at 9:00, the edit at 10:00, the last finding at 11:00.
    DB::table('submission_revisions')->where('id', $edit)->update(['created_at' => '2026-11-15 10:00:00']);
    foreach ([$held => ['cash_book.1.fund_tithe', 6000, 6500], $changed => ['cash_book.0.fund_tithe', 5000, 4000]] as $id => [$place, $old, $new]) {
        DB::table('audit_findings')->where('id', $id)->update(['path' => $place, 'correction' => json_encode(['path' => $place, 'old' => $old, 'new' => $new]), 'created_at' => '2026-11-15 09:00:00']);
    }
    DB::table('audit_findings')->where('id', $before)->update(['path' => 'cash_book.2', 'created_at' => '2026-11-15 09:00:00']);
    DB::table('audit_findings')->where('id', $after)->update(['path' => 'cash_book.2.receipt_no', 'created_at' => '2026-11-15 11:00:00']);
    $read = fn () => DB::table('audit_findings')->whereIn('id', [$held, $changed, $before, $after])->orderBy('id')
        ->get(['id', 'path', 'correction', 'status', 'updated_at'])->keyBy('id')->map(fn ($r) => (array) $r)->all();
    $stored = $read();

    (require database_path('migrations/2026_12_30_200009_name_finding_rows.php'))->up();
    $now = $read();

    // Its cell still holds 6,000: the correction, and the finding's path on the same row, by id.
    expect($now[$held]['path'])->toBe("cash_book.~{$ids[1]}.fund_tithe")
        ->and(json_decode((string) $now[$held]['correction'], true))->toBe(['path' => "cash_book.~{$ids[1]}.fund_tithe", 'old' => 6000, 'new' => 6500])
        // Its cell now holds 5,500: kept by place, whole.
        ->and($now[$changed])->toBe($stored[$changed])
        // Raised before the edit, with no correction: kept by place.
        ->and($now[$before])->toBe($stored[$before])
        // Raised after the edit: by id.
        ->and($now[$after]['path'])->toBe("cash_book.~{$ids[2]}.receipt_no");
    foreach ([$held, $after] as $id) {
        expect($now[$id]['status'])->toBe($stored[$id]['status'])->and($now[$id]['updated_at'])->toBe($stored[$id]['updated_at']);
    }

    // Run again: nothing changes.
    (require database_path('migrations/2026_12_30_200009_name_finding_rows.php'))->up();
    expect($read())->toBe($now);
});

test('migration 200009 keeps by place a finding whose report was returned after it, since a draft save writes no revision (L338.1)', function () {
    [$church, $treasurer, $pastor, $form] = p11kSetup('Returned Paths Church');
    $auditor = p336fAuditor($church);
    $sent = p11kSend($treasurer, $form, p11kSabbath('2026-11-14'), [[null, 7, 5000, 0, 0], [null, 8, 6000, 0, 0], [null, 9, 7000, 0, 0]]);
    $ids = array_column($sent->answers['cash_book'], '_row');
    $finding = $this->postJson("/api/v1/submissions/{$sent->id}/findings", ['note' => 'Receipt 8 not seen', 'path' => 'cash_book.1'], p11kH($auditor))->assertCreated()->json('finding.id');
    // Returned, then the first row removed in the draft: place 1 now holds the receipt-9 row.
    $this->postJson("/api/v1/submissions/{$sent->id}/return", ['note' => 'Recount the cash'], p11kH($pastor))->assertOk();
    $sent->refresh();
    $rows = array_values(array_filter($sent->answers['cash_book'], fn ($row, $key) => is_int($key) && ($row['_row'] ?? null) !== $ids[0], ARRAY_FILTER_USE_BOTH));
    $revisions = DB::table('submission_revisions')->where('submission_id', $sent->id)->count();
    $this->putJson("/api/v1/submissions/{$sent->id}", ['answers' => ['cash_book' => $rows], 'changed_paths' => ["cash_book.~{$ids[0]}"], 'base_version' => $sent->answers_version], p11kH($treasurer))->assertOk();
    expect(DB::table('submission_revisions')->where('submission_id', $sent->id)->count())->toBe($revisions)
        ->and(array_column(array_filter($sent->refresh()->answers['cash_book'], 'is_int', ARRAY_FILTER_USE_KEY), '_row'))->toBe([$ids[1], $ids[2]]);
    // As stored before L336.8, by place: raised at 9:00, returned at 10:00.
    DB::table('submission_revisions')->where('submission_id', $sent->id)->where('action', 'return')->update(['created_at' => '2026-11-15 10:00:00']);
    DB::table('audit_findings')->where('id', $finding)->update(['path' => 'cash_book.1', 'created_at' => '2026-11-15 09:00:00']);
    $stored = (array) DB::table('audit_findings')->where('id', $finding)->first(['path', 'correction', 'status', 'updated_at']);

    (require database_path('migrations/2026_12_30_200009_name_finding_rows.php'))->up();

    // Never named onto the receipt-9 row, which now holds its place: kept by place, whole.
    expect((array) DB::table('audit_findings')->where('id', $finding)->first(['path', 'correction', 'status', 'updated_at']))->toBe($stored);
});
