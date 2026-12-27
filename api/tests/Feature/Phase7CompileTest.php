<?php

use App\Models\Church;
use App\Models\Department;
use App\Models\District;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Services\Export\Compiler;
use App\Services\Structure\StructureTimeline;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\IOFactory;

/*
 * Phase 7, L197: one compiling engine for the zone summary and the Union report. The totals equal
 * the sum of the district reports (a fields section, a table, a matrix and a church table), only
 * sent reports count, hidden items add nothing, a giving section never appears, the zone summary
 * keeps to its zone, a director outside the form gets 403, and the PDF and the Excel (paper sheet
 * and Districts sheet) are made.
 */

const P7C_KEY = 'p7_compile';

function p7cIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p7cAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** The test form: fields (number, money, text, percent, a hidden item), a table, a matrix, a church table, giving, a repeating table and a sign-off. */
function p7cDefinition(): array
{
    $label = fn (string $en) => ['en' => $en];

    return [
        'schema_version' => 2, 'key' => P7C_KEY, 'title' => $label('P7 COMPILE TEST'), 'cycle' => 'quarterly',
        'subject_level' => 'district', 'entry_mode' => 'district',
        'header' => [['key' => 'h_district', 'label' => $label('DISTRICT'), 'source' => 'district.name'], ['key' => 'h_quarter', 'label' => $label('QUARTER'), 'source' => 'period.label']],
        'sections' => [
            ['key' => 'a', 'letter' => 'A', 'title' => $label('GENERAL'), 'layout' => 'fields', 'fields' => [
                ['key' => 'a1', 'no' => '1', 'type' => 'integer', 'label' => $label('Meetings')],
                ['key' => 'a2', 'no' => '2', 'type' => 'currency', 'label' => $label('Offering')],
                ['key' => 'a3', 'no' => '3', 'type' => 'text', 'label' => $label('Remarks')],
                ['key' => 'a4', 'no' => '4', 'type' => 'percent', 'label' => $label('Target reached')],
                ['key' => 'has_camp', 'no' => '5', 'type' => 'yes_no', 'label' => $label('Camp held')],
                ['key' => 'camp', 'no' => '6', 'type' => 'integer', 'label' => $label('Campers'), 'visible_if' => '$has_camp = true'],
            ]],
            ['key' => 't', 'letter' => 'B', 'title' => $label('ACTIVITIES'), 'layout' => 'table', 'rows' => [
                ['key' => 't1', 'no' => '1', 'type' => 'integer', 'label' => $label('Visits')],
                ['key' => 't2', 'no' => '2', 'type' => 'integer', 'label' => $label('Studies')],
            ]],
            ['key' => 'm', 'letter' => 'C', 'title' => $label('MEMBERS'), 'layout' => 'matrix',
                'columns' => [['key' => 'male', 'type' => 'integer', 'label' => $label('Male'), 'total' => 'sum'],
                    ['key' => 'female', 'type' => 'integer', 'label' => $label('Female'), 'total' => 'sum'],
                    ['key' => 'total', 'type' => 'integer', 'label' => $label('Total'), 'calc' => '$male + $female', 'total' => 'sum']],
                'rows' => [['key' => 'r1', 'label' => $label('Adults')], ['key' => 'r2', 'label' => $label('Youth')]]],
            ['key' => 'c', 'letter' => 'D', 'title' => $label('CHURCHES'), 'layout' => 'church_table',
                'columns' => [['key' => 'members', 'type' => 'integer', 'label' => $label('Members'), 'total' => 'sum'],
                    ['key' => 'tithe', 'type' => 'currency', 'label' => $label('Tithe'), 'total' => 'sum'],
                    ['key' => 'note', 'type' => 'text', 'label' => $label('Note')]]],
            ['key' => 'gv', 'letter' => 'E', 'title' => $label('MEMBERS GIVING'), 'layout' => 'fields', 'personal_data' => 'giving', 'fields' => [
                ['key' => 'gv_member', 'type' => 'text', 'label' => $label('Member'), 'member_name' => true],
                ['key' => 'gv_amount', 'type' => 'currency', 'label' => $label('Gift')],
            ]],
            ['key' => 'rt', 'letter' => 'F', 'title' => $label('EVENTS'), 'layout' => 'repeating_table', 'printed_rows' => 4,
                'columns' => [['key' => 'event', 'type' => 'text', 'label' => $label('Event')], ['key' => 'people', 'type' => 'integer', 'label' => $label('People'), 'total' => 'sum']]],
            ['key' => 'so', 'title' => $label(''), 'layout' => 'sign_off', 'entries' => [['role' => 'submitter', 'label' => $label('District leader')]]],
        ],
    ];
}

/** The test form, owned by Youth (published, applying from the start). */
function p7cForm(): Form
{
    return p7cIn(function () {
        $existing = Form::query()->where('key', P7C_KEY)->first();
        if ($existing) {
            return $existing;
        }
        $form = Form::query()->create([
            'key' => P7C_KEY, 'name' => 'P7 Compile Test', 'department_id' => Department::query()->where('key', 'youth_chaplaincy_music')->value('id'),
            'cycle' => 'quarterly', 'subject_level' => 'district', 'status' => 'published', 'filler' => 'pastorate', 'requires_sign_off' => false,
        ]);
        $version = FormVersion::query()->create([
            'form_id' => $form->id, 'version' => 1, 'definition' => p7cDefinition(), 'checksum' => hash('sha256', json_encode(p7cDefinition())),
            'cycle' => 'quarterly', 'subject_level' => 'district', 'state' => 'published', 'published_at' => '2025-06-01 08:00:00',
        ]);
        $form->update(['current_version_id' => $version->id]);

        return $form->fresh();
    });
}

function p7cQuarter(int $year = 2026, int $number = 3): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', $year)->where('number', $number)->firstOrFail();
}

/** A report of the district with its answers ($churchRows: church id => [members, tithe]). */
function p7cReport(District $district, Period $period, array $answers, string $status = 'submitted'): Submission
{
    $form = p7cForm();

    return p7cIn(fn () => Submission::query()->create([
        'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => $period->id,
        'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
        'status' => $status, 'is_late' => false, 'submitted_at' => $status === 'draft' ? null : now(),
        'answers' => $answers, 'reference_no' => $status === 'draft' ? null : 'P7C-'.$district->id.'-'.$status,
    ]));
}

/** Answers with one church row per listed church of the district. */
function p7cAnswers(District $district, int $n, bool $camp = true): array
{
    $churches = p7cIn(fn () => Church::query()->whereIn('id', StructureTimeline::churchIds($district->id, p7cQuarter()->starts_on->toDateString()))->orderBy('id')->get());
    $rows = [];
    foreach ($churches as $i => $church) {
        $rows['church_'.$church->id] = ['_church_id' => $church->id, '_church_name' => $church->name, 'members' => $n + $i, 'tithe' => 1000 * $n, 'note' => 'ok'];
    }
    $rows['_totals'] = ['members' => array_sum(array_column($rows, 'members')), 'tithe' => array_sum(array_column($rows, 'tithe'))];

    return [
        'a' => ['a1' => $n, 'a2' => 100.5 * $n, 'a3' => "District {$n} remarks", 'a4' => 50 + $n, 'has_camp' => $camp, 'camp' => 10 * $n],
        't' => ['t1' => $n, 't2' => 2 * $n],
        'm' => ['r1' => ['male' => $n, 'female' => $n + 1, 'total' => 2 * $n + 1], 'r2' => ['male' => 1, 'female' => 2, 'total' => 3],
            '_totals' => ['male' => $n + 1, 'female' => $n + 3, 'total' => 2 * $n + 4]],
        'c' => $rows,
        'gv' => ['gv_member' => 'Secret Giver', 'gv_amount' => 777777],
        'rt' => [['event' => 'Rally', 'people' => 5 * $n], ['event' => 'Camp', 'people' => $n]],
    ];
}

/** The cell texts of the paper's table of a section, row label => cells. */
function p7cTable(array $paper, string $section): array
{
    $table = collect($paper['blocks'])->first(fn ($b) => $b['kind'] === 'table' && $b['section'] === $section);
    expect($table)->not->toBeNull("no table for section {$section}");
    $rows = [];
    foreach ($table['rows'] as $row) {
        $texts = array_map(fn ($c) => $c['text'] ?? '', $row['cells']);
        $rows[$texts[0] === '' || is_numeric($texts[0]) ? ($texts[1] ?? '') : $texts[0]] = $texts;
    }
    if ($table['totals'] !== null) {
        $rows['*totals*'] = array_map(fn ($c) => $c['text'] ?? '', $table['totals']['cells']);
    }

    return $rows;
}

beforeEach(function () {
    $this->director = $this->makeUser('departmental_director');
    $this->postToUnit($this->director, 'youth_chaplaincy_music');
    $this->makerere = $this->district('Makerere');
    $this->zone = p7cIn(fn () => Zone::query()->findOrFail($this->makerere->zone_id));
    $on = p7cQuarter()->starts_on->toDateString();
    $inZone = p7cIn(fn () => District::query()->whereIn('id', StructureTimeline::districtIds($this->zone->id, $on))->where('id', '!=', $this->makerere->id)->orderBy('name')->get());
    $this->second = $inZone->first();
    $this->third = $inZone->skip(1)->first();
    $this->away = p7cIn(fn () => District::query()->whereIn('id', StructureTimeline::listedDistrictIds($on))
        ->whereNotIn('id', StructureTimeline::districtIds($this->zone->id, $on))->orderBy('name')->firstOrFail());
});

test('the compiled totals equal the sum of the sent district reports, for fields, a table, a matrix and a church table', function () {
    $q = p7cQuarter();
    p7cReport($this->makerere, $q, p7cAnswers($this->makerere, 2));
    p7cReport($this->second, $q, p7cAnswers($this->second, 3, camp: false)); // its campers are hidden: they add nothing
    p7cReport($this->third, $q, p7cAnswers($this->third, 40), 'returned');   // returned: not counted
    p7cReport($this->away, $q, p7cAnswers($this->away, 50), 'draft');        // a draft: not counted (and another zone)

    $json = $this->getJson('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled?zone={$this->zone->id}", p7cAs($this->director))->assertOk()->json();
    $paper = $json['paper'];
    $expected = count(p7cIn(fn () => StructureTimeline::districtIds($this->zone->id, $q->starts_on->toDateString())));

    expect($json['sent'])->toBe(2)->and($json['expected'])->toBe($expected)
        ->and($json['subject_level'])->toBe('district')
        ->and($json['scope'])->toBe(['type' => $this->zone->type, 'id' => $this->zone->id, 'name' => $this->zone->name])
        ->and($paper['submission']['status'])->toBe('compiled')
        ->and($paper['compiled']['sent'])->toBe(2)
        ->and($paper['blocks'][0])->toMatchArray(['kind' => 'note', 'role' => 'compiled'])
        ->and($paper['blocks'][0]['text'])->toContain('Compiled from 2 of '.$expected)->toContain($this->zone->name)->toContain($q->label)
        ->and($paper['blocks'][1])->toMatchArray(['kind' => 'note', 'role' => 'compiled_text']);

    // Fields: numbers summed; text, percentage and yes/no print "—"; the hidden campers of the second report add nothing.
    $a = p7cTable($paper, 'a');
    expect($a['Meetings'][2])->toBe('5')
        ->and($a['Offering'][2])->toBe('503')        // 201 + 301.5 = 502.5, printed as money without decimals
        ->and($a['Remarks'][2])->toBe(Compiler::DASH)
        ->and($a['Target reached'][2])->toBe(Compiler::DASH)
        ->and($a['Camp held'][2])->toBe(Compiler::DASH)
        ->and($a['Campers'][2])->toBe('20');
    // A table by row key.
    $t = p7cTable($paper, 't');
    expect($t['Visits'][2])->toBe('5')->and($t['Studies'][2])->toBe('10');
    // A matrix by cell, with its totals row.
    $m = p7cTable($paper, 'm');
    expect($m['Adults'])->toBe(['Adults', '5', '7', '12'])
        ->and($m['Youth'])->toBe(['Youth', '2', '4', '6'])
        ->and($m['*totals*'])->toBe(['Total', '7', '11', '18']);
    // A church table: one row per sent district, then the total.
    $c = p7cTable($paper, 'c');
    $mk = p7cAnswers($this->makerere, 2)['c']['_totals'];
    $sd = p7cAnswers($this->second, 3)['c']['_totals'];
    expect($c[$this->makerere->name][1])->toBe((string) $mk['members'])
        ->and($c[$this->second->name][1])->toBe((string) $sd['members'])
        ->and($c[$this->makerere->name][3])->toBe(Compiler::DASH)
        ->and($c)->not->toHaveKey($this->third->name)
        ->and($c['*totals*'][1])->toBe((string) ($mk['members'] + $sd['members']))
        ->and($c['*totals*'][2])->toBe(number_format($mk['tithe'] + $sd['tithe']));
    // A repeating table: its totals only, no rows.
    $rt = collect($paper['blocks'])->first(fn ($b) => $b['kind'] === 'table' && $b['section'] === 'rt');
    expect($rt['rows'])->toBe([])->and(end($rt['totals']['cells'])['text'])->toBe('30');

    // Never giving (D2), never a sign-off, never late (D53).
    $text = json_encode($json);
    expect($text)->not->toContain('Secret Giver')->not->toContain('777777')->not->toContain('MEMBERS GIVING')
        ->and(collect($paper['blocks'])->pluck('section')->filter()->unique()->values()->all())->not->toContain('gv')->not->toContain('so')
        ->and($text)->not->toContain('is_late')->not->toContain('"late"')->not->toContain('on_time');
    // The header: the period, and "—" for the district.
    expect(collect($paper['title_block'])->pluck('value', 'label')->all())->toBe(['DISTRICT' => Compiler::DASH, 'QUARTER' => $q->label]);

    // Who is in: every district of the zone, sent or not submitted (past due).
    $districts = collect($json['districts'])->keyBy('district.name');
    expect($districts)->toHaveCount($expected)
        ->and($districts[$this->makerere->name]['status'])->toBe('sent')
        ->and($districts[$this->makerere->name]['submission_id'])->not->toBeNull()
        ->and($districts[$this->third->name]['status'])->toBe('not_submitted')
        ->and($districts[$this->third->name]['submission_id'])->toBeNull()
        ->and($districts->keys())->not->toContain($this->away->name);
});

test('the Union report covers the conference; a director outside the form gets 403; a pastor cannot compile a zone', function () {
    $q = p7cQuarter();
    p7cReport($this->makerere, $q, p7cAnswers($this->makerere, 2));
    p7cReport($this->away, $q, p7cAnswers($this->away, 5));

    $json = $this->getJson('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled", p7cAs($this->director))->assertOk()->json();
    expect($json['scope']['type'])->toBe('conference')->and($json['scope']['id'])->toBeNull()
        ->and($json['sent'])->toBe(2)
        ->and($json['expected'])->toBe(count(p7cIn(fn () => StructureTimeline::listedDistrictIds($q->starts_on->toDateString()))))
        ->and(p7cTable($json['paper'], 'a')['Meetings'][2])->toBe('7');

    $women = $this->makeUser('departmental_director');
    $this->postToUnit($women, 'women_children');
    $this->getJson('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled", p7cAs($women))->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    $this->get('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled.xlsx", p7cAs($women))->assertForbidden();

    $pastor = $this->makeUser('district_pastor', $this->makerere);
    $this->getJson('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled?zone={$this->zone->id}", p7cAs($pastor))->assertForbidden();
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $this->zone->id);
    $this->getJson('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled?zone={$this->zone->id}", p7cAs($leader))->assertOk();
    $this->getJson('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled", p7cAs($leader))->assertForbidden();

    $this->getJson('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled?zone=99999999", p7cAs($this->director))->assertNotFound();
    $this->getJson('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled?zone=abc", p7cAs($this->director))->assertUnprocessable();
    $month = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->firstOrFail();
    $this->getJson('/api/v1/forms/'.P7C_KEY."/periods/{$month->id}/compiled", p7cAs($this->director))->assertUnprocessable()->assertJsonPath('error.details.field', 'period');
});

test('the PDF and the Excel are made: the paper sheet with the totals, and the Districts sheet with subtotals and not submitted rows', function () {
    $q = p7cQuarter();
    p7cReport($this->makerere, $q, p7cAnswers($this->makerere, 2));
    p7cReport($this->second, $q, p7cAnswers($this->second, 3));
    p7cReport($this->away, $q, p7cAnswers($this->away, 5));

    $this->get('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled.pdf?zone={$this->zone->id}", p7cAs($this->director))
        ->assertOk()->assertHeader('content-type', 'application/pdf');
    $response = $this->get('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/compiled.xlsx", p7cAs($this->director))->assertOk();
    $book = IOFactory::load($response->getFile()->getPathname());
    expect($book->getSheetCount())->toBe(2)->and($book->getSheet(1)->getTitle())->toBe('Districts');

    $paperText = implode("\n", array_map(fn ($r) => implode('|', array_filter($r, fn ($c) => $c !== null)), $book->getSheet(0)->toArray()));
    expect($paperText)->toContain('Compiled from 3 of')->not->toContain('777777')->not->toContain('Secret Giver');

    $rows = $book->getSheet(1)->toArray(null, false, false);
    $header = $rows[0];
    $col = fn (string $label) => array_search($label, $header, true);
    expect($header[2])->toBe('Status')
        ->and($col('1. Meetings'))->not->toBeFalse()
        ->and($col('Adults — Male'))->not->toBeFalse()
        ->and(collect($header)->contains(fn ($h) => is_string($h) && str_contains($h, 'Gift')))->toBeFalse();
    $byDistrict = collect($rows)->slice(1)->keyBy(fn ($r) => $r[1] !== null && $r[1] !== '' ? $r[1] : $r[0]);
    expect($byDistrict[$this->makerere->name][$col('1. Meetings')])->toBe(2)
        ->and($byDistrict[$this->makerere->name][2])->toBe('sent')
        ->and($byDistrict[$this->makerere->name][$col('Adults — Male')])->toBe(2)
        ->and($byDistrict[$this->third->name][2])->toBe('not submitted')
        ->and($byDistrict[$this->third->name][$col('1. Meetings')])->toBeNull()
        ->and($byDistrict[$this->zone->name.' total'][$col('1. Meetings')])->toBe(5)
        ->and(collect($rows)->last()[0])->toBe($this->cuc()->name.' total')
        ->and(collect($rows)->last()[$col('1. Meetings')])->toBe(10)
        ->and(collect($rows)->last()[$col('2. Offering (UGX)') !== false ? $col('2. Offering (UGX)') : $col('2. Offering')])->toEqual(1005);
});

test('the old assembled route is the compiled one, for every form', function () {
    $q = p7cQuarter();
    p7cReport($this->makerere, $q, p7cAnswers($this->makerere, 2));
    $response = $this->get('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/assembled.xlsx?zone={$this->zone->id}", p7cAs($this->director))->assertOk();
    $book = IOFactory::load($response->getFile()->getPathname());
    expect($book->getSheetCount())->toBe(2);
    $this->get('/api/v1/forms/'.P7C_KEY."/periods/{$q->id}/assembled.pdf", p7cAs($this->director))->assertOk();
});
