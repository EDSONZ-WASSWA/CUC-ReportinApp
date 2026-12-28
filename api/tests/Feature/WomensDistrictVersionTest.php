<?php

use App\Models\AppNotification;
use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Services\Export\Compiler;
use App\Services\Structure\StructureTimeline;
use App\Services\SubmissionService;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\PermissionRegistrar;

/*
 * L118, D36, D65: the Women's Ministries report is filled per district from the first quarter after
 * its district version is published. The suite seeds on 15 Nov 2026, so Q4 2026 stays a zone quarter
 * and Q1 2027 is the first district one. Zone reports stay on their version and keep assembling as
 * before; the assembled sheet adds up a zone's districts, and a chosen zone lists its districts.
 */

const WD_KEY = 'womens_ministries_q';

function wdIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function wdHeaders(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function wdForm(): Form
{
    return wdIn(fn () => Form::query()->with('versions')->where('key', WD_KEY)->firstOrFail());
}

function wdQuarter(int $year, int $number): Period
{
    return Period::withoutGlobalScope('conference')->where('conference_id', test()->cuc()->id)
        ->where('cycle', 'quarterly')->where('year', $year)->where('number', $number)->firstOrFail();
}

function wdPastor(string $district): User
{
    return test()->makeUser('district_pastor', test()->district($district));
}

function wdZoneLeader(int $zoneId): User
{
    $leader = test()->makeUser('zone_leader');
    test()->postToZone($leader, $zoneId);

    return $leader;
}

/** A sent report (status set directly: a quarter's send gate opens only after it ends). */
function wdReport(User $author, Period $quarter, int $retreats, int $baptisms): Submission
{
    return wdIn(function () use ($author, $quarter, $retreats, $baptisms) {
        $draft = SubmissionService::draft($author, wdForm(), $quarter);
        $draft = SubmissionService::saveDraft($draft, ['report' => ['retreats' => $retreats, 'baptisms' => $baptisms]], [], $author);
        $draft->forceFill(['status' => 'submitted', 'submitted_by' => $author->id, 'submitted_at' => now()])->save();

        return $draft->fresh();
    });
}

/** @return array<string, list<string>> first cell => the row */
function wdRows(array $model): array
{
    return collect(paperTableRows($model))->keyBy(fn ($row) => $row[0])->all();
}

/** The cell of a field's column in an assembled row. */
function wdCell(array $model, array $row, string $label): string
{
    $index = array_search($label, paperTableColumns($model), true);
    expect($index)->not->toBeFalse();

    return $row[$index];
}

test('the period decides the version: zone quarters stay zone reports, the next quarter is per district', function () {
    $form = wdForm();
    $q4 = wdQuarter(2026, 4);
    $q1 = wdQuarter(2027, 1);
    $zoneVersion = $form->versionForPeriod($q4);
    $districtVersion = $form->versionForPeriod($q1);

    expect($zoneVersion->subject_level)->toBe('zone')
        ->and($districtVersion->subject_level)->toBe('district')
        ->and($districtVersion->version)->toBeGreaterThan($zoneVersion->version)
        ->and($form->subjectLevelFor($q4))->toBe('zone')
        ->and($form->subjectLevelFor($q1))->toBe('district')
        ->and($form->subject_level)->toBe('zone'); // the form row follows today's version

    $makerere = $this->district('Makerere');
    $pastor = wdPastor('Makerere');
    $leader = wdZoneLeader($makerere->zone_id);
    $draft = fn (User $u, Period $p) => $this->postJson('/api/v1/forms/'.WD_KEY."/periods/{$p->id}/draft", [], wdHeaders($u));

    $zoneDraft = $draft($leader, $q4)->assertOk()->json('submission');
    $districtDraft = $draft($pastor, $q1)->assertOk()->json('submission');
    $draft($pastor, $q4)->assertForbidden();
    $draft($leader, $q1)->assertForbidden();

    $stored = fn (array $s) => Submission::withoutGlobalScope('conference')->findOrFail($s['id']);
    expect($stored($zoneDraft)->subject_type)->toBe('zone')
        ->and($stored($zoneDraft)->form_version_id)->toBe($zoneVersion->id)
        ->and($stored($districtDraft)->subject_type)->toBe('district')
        ->and($stored($districtDraft)->district_id)->toBe($makerere->id)
        ->and($stored($districtDraft)->form_version_id)->toBe($districtVersion->id);
});

/** A compiled figure (L197): the value printed under a column or beside a line of that label. */
function wdCompiled(array $paper, string $label): ?string
{
    foreach ($paper['blocks'] as $block) {
        if ($block['kind'] === 'table') {
            $index = array_search($label, array_column($block['columns'], 'label'), true);
            if ($index !== false && isset($block['rows'][0])) {
                return $block['rows'][0]['cells'][$index]['text'] ?? null;
            }
        }
        if ($block['kind'] === 'lines') {
            foreach ($block['items'] as $item) {
                if ($item['label'] === $label) {
                    return $item['value'];
                }
            }
        }
    }

    return null;
}

test('an old zone quarter compiles its zone reports; a district quarter adds up the districts, and a zone summary its own (L197)', function () {
    $makerere = $this->district('Makerere');
    $ckz = wdIn(fn () => Zone::query()->findOrFail($makerere->zone_id));
    $ekz = wdIn(fn () => Zone::query()->where('code', 'EKZ')->firstOrFail());
    $q4 = wdQuarter(2026, 4);
    $q1 = wdQuarter(2027, 1);
    $president = $this->makeUser('president');

    wdReport(wdZoneLeader($ckz->id), $q4, 9, 2);
    wdReport(wdPastor('Makerere'), $q1, 3, 1);
    wdReport(wdPastor('Wakiso'), $q1, 4, 0);
    wdReport(wdPastor('Kireka'), $q1, 5, 6);

    // The zone quarter: one subject per zone, the zone reports summed.
    // Called outside a request: the president's permissions are read in the conference's team.
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->cuc()->id);
    $zoneSheet = wdIn(fn () => Compiler::build($president, wdForm(), $q4));
    $subjects = collect($zoneSheet['districts'])->keyBy('zone.name');
    expect($zoneSheet['subject_level'])->toBe('zone')
        ->and($zoneSheet['sent'])->toBe(1)
        ->and(wdCompiled($zoneSheet['paper'], 'Retreats/Congress/Conference'))->toBe('9')
        ->and($subjects[$ckz->name]['status'])->toBe('sent')
        ->and($subjects[$ckz->name]['district'])->toBeNull()
        ->and($subjects[$ekz->name]['status'])->not->toBe('sent');

    // The district quarter over the conference, then the director's zone summary (D36).
    $on = $q1->starts_on->toDateString();
    $sheet = wdIn(fn () => Compiler::build($president, wdForm(), $q1));
    expect($sheet['subject_level'])->toBe('district')
        ->and($sheet['sent'])->toBe(3)
        ->and($sheet['expected'])->toBe(count(wdIn(fn () => StructureTimeline::listedDistrictIds($on))))
        ->and(wdCompiled($sheet['paper'], 'Retreats/Congress/Conference'))->toBe('12')
        ->and(wdCompiled($sheet['paper'], 'Baptisms'))->toBe('7');
    $summary = wdIn(fn () => Compiler::build($president, wdForm(), $q1, $ckz));
    $names = collect($summary['districts'])->pluck('status', 'district.name');
    expect($summary['paper']['meta']['subject'])->toBe($ckz->name)
        ->and(wdCompiled($summary['paper'], 'Retreats/Congress/Conference'))->toBe('7')
        ->and(wdCompiled($summary['paper'], 'Baptisms'))->toBe('1')
        ->and($names['Makerere'])->toBe('sent')->and($names['Wakiso'])->toBe('sent')
        ->and($names)->toHaveCount(count(wdIn(fn () => StructureTimeline::districtIds($ckz->id, $on))))
        ->and($names)->not->toHaveKey('Kireka');

    // The same through the export route, for the Women's director (Seen by, D27): the paper and the Districts sheet.
    $director = $this->makeUser('departmental_director');
    $this->postToUnit($director, 'women_children');
    $response = $this->get('/api/v1/forms/'.WD_KEY."/periods/{$q1->id}/assembled.xlsx?zone={$ckz->id}", wdHeaders($director));
    $response->assertOk();
    $book = IOFactory::load($response->getFile()->getPathname());
    $text = '';
    foreach ($book->getSheet(1)->toArray() as $row) {
        $text .= implode('|', array_map('strval', array_filter($row, fn ($c) => $c !== null)))."\n";
    }
    expect($text)->toContain('Makerere')->and($text)->toContain('not submitted')->and($text)->not->toContain('Kireka');
    $this->get('/api/v1/forms/'.WD_KEY."/periods/{$q1->id}/assembled.pdf?zone={$ckz->id}", wdHeaders($director))->assertOk();
    $this->get('/api/v1/forms/'.WD_KEY."/periods/{$q1->id}/assembled.pdf?zone=99999999", wdHeaders($director))->assertNotFound();
    $this->get('/api/v1/forms/'.WD_KEY."/periods/{$q1->id}/assembled.pdf?zone=abc", wdHeaders($director))->assertUnprocessable();
});

test('after the switch, lists and dashboards read each quarter\'s own subject', function () {
    $this->onDate('2027-02-10 09:00:00');
    $form = wdForm();
    expect($form->subject_level)->toBe('district');
    $q4 = wdQuarter(2026, 4);
    $q1 = wdQuarter(2027, 1);
    $makerere = $this->district('Makerere');
    $pastor = wdPastor('Makerere');
    $leader = wdZoneLeader($makerere->zone_id);

    // My Forms with past periods: the pastor is offered the district quarter only, the zone leader the zone one.
    $mine = fn (User $u) => collect($this->getJson('/api/v1/my/forms?include_past=1', wdHeaders($u))->assertOk()->json('data'))
        ->where('form.key', WD_KEY)->pluck('period.id')->all();
    expect($mine($pastor))->toContain($q1->id)->not->toContain($q4->id)
        ->and($mine($leader))->toContain($q4->id)->not->toContain($q1->id);

    // The district's quarter tab lists the report only for quarters it is a district report.
    $quarterTab = fn (int $year, int $q) => collect($this->getJson("/api/v1/districts/{$makerere->id}/quarter?year={$year}&quarter={$q}", wdHeaders($pastor))
        ->assertOk()->json('forms'))->pluck('form.key')->all();
    expect($quarterTab(2027, 1))->toContain(WD_KEY)
        ->and($quarterTab(2026, 4))->not->toContain(WD_KEY);

    // The Women's director's dashboard counts zones in a zone quarter and districts in a district one.
    $director = $this->makeUser('departmental_director');
    $this->postToUnit($director, 'women_children');
    $status = fn (Period $p) => $this->getJson("/api/v1/dashboard?period={$p->id}", wdHeaders($director))->assertOk()->json('submission_status');
    $zones = count(StructureTimeline::listedZoneIds($q4->starts_on->toDateString(), $this->cuc()->id));
    $districts = count(StructureTimeline::listedDistrictIds($q1->starts_on->toDateString(), $this->cuc()->id));
    expect($status($q4)['expected'])->toBe($zones)
        ->and($status($q1)['expected'])->toBe($districts);
});

test('the manual reminder for a district quarter goes to district pastors, for a zone quarter to zone leaders', function () {
    $this->onDate('2027-02-10 09:00:00');
    $officer = $this->makeUser('executive_secretary');
    $makerere = $this->district('Makerere');
    $pastor = wdPastor('Makerere');
    $leader = wdZoneLeader($makerere->zone_id);
    $remind = fn (Period $p) => $this->postJson('/api/v1/admin/reminders', ['form_key' => WD_KEY, 'period_id' => $p->id], wdHeaders($officer))->assertOk();
    $count = fn (User $u, Period $p) => AppNotification::withoutGlobalScope('conference')->where('user_id', $u->id)
        ->where('type', 'report_reminder')->where('data->period_id', $p->id)->count();

    $remind(wdQuarter(2027, 1));
    $remind(wdQuarter(2026, 4));

    expect($count($pastor, wdQuarter(2027, 1)))->toBe(1)
        ->and($count($leader, wdQuarter(2027, 1)))->toBe(0)
        ->and($count($leader, wdQuarter(2026, 4)))->toBe(1)
        ->and($count($pastor, wdQuarter(2026, 4)))->toBe(0);
});
