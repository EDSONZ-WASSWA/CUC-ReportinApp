<?php

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\District;
use App\Models\Form;
use App\Models\FormAudience;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Models\Zone;
use App\Services\Structure\StructureTimeline;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\IOFactory;

/*
 * Phase 7 API review (L211.1): only a report's active blocks count and print. A report sent as
 * whole-district counts only its `_district` block and a per-church one only its church blocks,
 * wherever values were left over from the other mode: in the compiled JSON, the PDF's data, the
 * Excel Districts sheet and one report's own paper. Then the compile's other review fixes: no
 * declaration, signature, sign-off or office-use section (L210.2, L211.6), a matrix totalled from
 * its rows, the sums not trimmed again, no giving section for anyone (D2), the section cut (D27,
 * D68), `422 not_compilable` and the per-user limit on the compiled files (L211.7).
 */

const P7B_KEY = 'p7_blocks';

function p7bIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p7bAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** A blocks form (per church or whole district) with the sections a compiled report must leave out. */
function p7bDefinition(): array
{
    $l = fn (string $en) => ['en' => $en];

    return [
        'schema_version' => 2, 'key' => P7B_KEY, 'title' => $l('P7 BLOCKS TEST'), 'cycle' => 'quarterly',
        'subject_level' => 'district', 'entry_mode' => 'both',
        'header' => [['key' => 'h_quarter', 'label' => $l('QUARTER'), 'source' => 'period.label']],
        'sections' => [
            ['key' => 'church', 'title' => $l('CHURCH REPORT'), 'layout' => 'blocks', 'block_sections' => [
                ['key' => 'head', 'title' => $l('MEMBERSHIP'), 'layout' => 'fields', 'fields' => [
                    ['key' => 'members', 'no' => '1', 'type' => 'integer', 'label' => $l('Block members')],
                    ['key' => 'extra', 'no' => '2', 'type' => 'integer', 'label' => $l('Small church visits'), 'visible_if' => '$members < 100'],
                ]],
                ['key' => 'tithes', 'title' => $l('TITHES'), 'layout' => 'matrix',
                    'columns' => [['key' => 'amount', 'type' => 'integer', 'label' => $l('Amount'), 'total' => 'sum']],
                    'rows' => [['key' => 'tithe', 'label' => $l('Tithe returned')], ['key' => 'offering', 'label' => $l('Offering given')]]],
                ['key' => 'gift', 'title' => $l('BLOCK GIVING'), 'layout' => 'fields', 'personal_data' => 'giving', 'fields' => [
                    ['key' => 'giver', 'type' => 'text', 'label' => $l('Giver'), 'member_name' => true],
                    ['key' => 'gift_amount', 'type' => 'currency', 'label' => $l('Gift')],
                ]],
                ['key' => 'sign', 'title' => $l('Signatures and Rubber Stamp'), 'layout' => 'fields', 'fields' => [
                    ['key' => 'declaration', 'type' => 'declaration', 'label' => $l('I certify this block is accurate')],
                ]],
                ['key' => 'sign_off', 'layout' => 'sign_off', 'entries' => [['role' => 'pastor', 'label' => $l('District Leader')]]],
            ]],
            ['key' => 'm', 'letter' => 'B', 'title' => $l('MEMBERS'), 'layout' => 'matrix',
                'columns' => [['key' => 'male', 'type' => 'integer', 'label' => $l('Male'), 'total' => 'sum'],
                    ['key' => 'female', 'type' => 'integer', 'label' => $l('Female'), 'total' => 'sum']],
                'rows' => [['key' => 'r1', 'label' => $l('Adults')], ['key' => 'r2', 'label' => $l('Youth')]]],
            ['key' => 'k', 'letter' => 'C', 'title' => $l('COUNTS'), 'layout' => 'fields', 'fields' => [
                ['key' => 'k1', 'no' => '1', 'type' => 'integer', 'label' => $l('Meetings held')],
                ['key' => 'k_confirm', 'no' => '2', 'type' => 'declaration', 'label' => $l('I confirm these counts')],
            ]],
            ['key' => 'n', 'letter' => 'N', 'title' => $l('CERTIFICATION'), 'layout' => 'fields', 'keep_together' => true, 'fields' => [
                ['key' => 'n_text', 'type' => 'static_text', 'text' => $l('I declare that the information above is correct.')],
                ['key' => 'n_name', 'type' => 'text', 'label' => $l('Name of the district leader')],
                ['key' => 'n_declaration', 'type' => 'declaration', 'label' => $l('Confirmed')],
            ]],
            ['key' => 'g', 'letter' => 'G', 'title' => $l('FOR CUC OFFICE USE'), 'layout' => 'fields', 'review_panel' => true, 'fields' => [
                ['key' => 'date_received', 'type' => 'date', 'label' => $l('Date Received')],
                ['key' => 'reviewed_by', 'type' => 'text', 'label' => $l('Reviewed By')],
            ]],
            ['key' => 'gv', 'letter' => 'E', 'title' => $l('MEMBERS GIVING'), 'layout' => 'fields', 'personal_data' => 'giving', 'fields' => [
                ['key' => 'gv_member', 'type' => 'text', 'label' => $l('Member'), 'member_name' => true],
                ['key' => 'gv_amount', 'type' => 'currency', 'label' => $l('Top gift')],
            ]],
            ['key' => 'so', 'layout' => 'sign_off', 'entries' => [['role' => 'submitter', 'label' => $l('District leader signs')]]],
        ],
    ];
}

/** The test form, owned by Youth. */
function p7bForm(): Form
{
    return p7bIn(function () {
        $existing = Form::query()->where('key', P7B_KEY)->first();
        if ($existing) {
            return $existing;
        }
        $form = Form::query()->create([
            'key' => P7B_KEY, 'name' => 'P7 Blocks Test', 'department_id' => Department::query()->where('key', 'youth_chaplaincy_music')->value('id'),
            'cycle' => 'quarterly', 'subject_level' => 'district', 'status' => 'published', 'filler' => 'pastorate', 'requires_sign_off' => false,
        ]);
        $version = FormVersion::query()->create([
            'form_id' => $form->id, 'version' => 1, 'definition' => p7bDefinition(), 'checksum' => hash('sha256', json_encode(p7bDefinition())),
            'cycle' => 'quarterly', 'subject_level' => 'district', 'state' => 'published', 'published_at' => '2025-06-01 08:00:00',
        ]);
        $form->update(['current_version_id' => $version->id]);

        return $form->fresh();
    });
}

function p7bQuarter(): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 3)->firstOrFail();
}

function p7bReport(District $district, array $answers): Submission
{
    $form = p7bForm();

    return p7bIn(fn () => Submission::query()->create([
        'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => p7bQuarter()->id,
        'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
        'status' => 'submitted', 'is_late' => false, 'submitted_at' => now(),
        'answers' => $answers, 'reference_no' => 'P7B-'.$district->id,
    ]));
}

/** One block of the test form. */
function p7bBlock(string $name, int $members, int $tithe, int $offering, int $extra = 5): array
{
    return ['_church_name' => $name, 'head' => ['members' => $members, 'extra' => $extra],
        'tithes' => ['tithe' => ['amount' => $tithe], 'offering' => ['amount' => $offering]],
        'gift' => ['giver' => 'Secret Block Giver', 'gift_amount' => 654321], 'sign' => ['declaration' => true]];
}

/** Sent as whole district (120 members), with per-church blocks left over (731 each). */
function p7bDistrictScope(): array
{
    return [
        '_meta' => ['scope' => 'district'],
        'church' => [
            '_district' => p7bBlock('All churches in the district', 120, 11, 5, extra: 9),
            'church_901' => p7bBlock('Leftover Church A', 731, 731, 731),
            'church_902' => p7bBlock('Leftover Church B', 731, 731, 731),
        ],
        'm' => ['r1' => ['male' => 2, 'female' => 3], 'r2' => ['male' => 1, 'female' => 1]],
        'k' => ['k1' => 4, 'k_confirm' => true],
        'n' => ['n_name' => 'Pastor Certifier', 'n_declaration' => true],
        'g' => ['reviewed_by' => 'Office Reviewer'],
        'gv' => ['gv_member' => 'Top Secret Giver', 'gv_amount' => 777001],
    ];
}

/** Sent per church (31 and 42 members), with a whole-district block left over (869). */
function p7bChurchScope(): array
{
    return [
        '_meta' => ['scope' => 'per_church'],
        'church' => [
            'church_903' => p7bBlock('Kept Church C', 31, 7, 2),
            'church_904' => p7bBlock('Kept Church D', 42, 8, 3),
            '_district' => p7bBlock('All churches in the district', 869, 869, 869),
        ],
        'm' => ['r1' => ['male' => 5, 'female' => 6], 'r2' => ['male' => 2, 'female' => 2]],
        'k' => ['k1' => 6, 'k_confirm' => true],
        'n' => ['n_name' => 'Pastor Certifier', 'n_declaration' => true],
        'gv' => ['gv_member' => 'Top Secret Giver', 'gv_amount' => 777001],
    ];
}

/** The cell texts of one table of the paper, row label => cells (`*totals*` for its totals row). */
function p7bTable(array $paper, string $section, ?string $block = null): array
{
    $table = collect($paper['blocks'])->first(fn ($b) => $b['kind'] === 'table' && $b['section'] === $section
        && ($block === null || ($b['block'] ?? null) === $block));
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

/** Every cell text of the paper's tables. */
function p7bCells(array $paper): array
{
    return collect($paper['blocks'])->where('kind', 'table')
        ->flatMap(fn ($t) => collect([...$t['rows'], ...($t['totals'] !== null ? [$t['totals']] : [])])->flatMap(fn ($r) => array_map(fn ($c) => (string) ($c['text'] ?? ''), $r['cells'])))
        ->values()->all();
}

/** The printed text of the PDF view drawn from a paper model (the data `compiled.pdf` renders). */
function p7bPdfText(array $paper): string
{
    $html = view('reports.submission', $paper)->render();
    $html = preg_replace('#<(style|script)\b[^>]*>.*?</\1>#is', '', $html);

    // A space before every tag, so the cells of a row do not run together.
    return html_entity_decode(strip_tags(str_replace('<', ' <', (string) $html)));
}

beforeEach(function () {
    $this->director = $this->makeUser('departmental_director');
    $this->postToUnit($this->director, 'youth_chaplaincy_music');
    $this->makerere = $this->district('Makerere');
    $this->zone = p7bIn(fn () => Zone::query()->findOrFail($this->makerere->zone_id));
    $on = p7bQuarter()->starts_on->toDateString();
    $this->second = p7bIn(fn () => District::query()->whereIn('id', StructureTimeline::districtIds($this->zone->id, $on))
        ->where('id', '!=', $this->makerere->id)->orderBy('name')->firstOrFail());
});

test('the compile counts only active blocks: whole district its _district block, per church its church blocks (L211.1)', function () {
    $q = p7bQuarter();
    p7bReport($this->makerere, p7bDistrictScope());
    p7bReport($this->second, p7bChurchScope());

    $json = $this->getJson('/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled?zone={$this->zone->id}", p7bAs($this->director))->assertOk()->json();
    $paper = $json['paper'];
    expect($json['sent'])->toBe(2);

    // 120 (whole district) + 31 + 42 (per church); the leftover 731s and 869 add nothing.
    $head = p7bTable($paper, 'head', '_compiled');
    expect($head['Block members'][2])->toBe('193');
    $tithes = p7bTable($paper, 'tithes', '_compiled');
    expect($tithes['Tithe returned'][1])->toBe('26')
        ->and($tithes['Offering given'][1])->toBe('10');
    expect(p7bCells($paper))->not->toContain('731')->not->toContain('869');
    // One compiled block, never the reports' own blocks.
    expect(collect($paper['blocks'])->where('kind', 'section_title')->where('caption', true)->pluck('block')->unique()->values()->all())->toBe(['_compiled']);

    // The PDF is drawn from this paper model: the same sums, never a leftover value.
    $pdf = p7bPdfText($paper);
    expect($pdf)->toMatch('/\b193\b/')->toMatch('/\b26\b/')
        ->not->toMatch('/\b731\b/')->not->toMatch('/\b869\b/')->not->toContain('Leftover Church');
    $this->get('/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled.pdf?zone={$this->zone->id}", p7bAs($this->director))
        ->assertOk()->assertHeader('content-type', 'application/pdf');

    // The Excel Districts sheet: each district's own active blocks, and the zone's total.
    $response = $this->get('/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled.xlsx?zone={$this->zone->id}", p7bAs($this->director))->assertOk();
    $book = IOFactory::load($response->getFile()->getPathname());
    $rows = $book->getSheet(1)->toArray(null, false, false);
    $col = array_search('1. Block members', $rows[0], true);
    $tithe = array_search('Tithe returned — Amount', $rows[0], true);
    expect($col)->not->toBeFalse()->and($tithe)->not->toBeFalse();
    $byDistrict = collect($rows)->slice(1)->keyBy(fn ($r) => $r[1] !== null && $r[1] !== '' ? $r[1] : $r[0]);
    expect($byDistrict[$this->makerere->name][$col])->toBe(120)
        ->and($byDistrict[$this->makerere->name][$tithe])->toBe(11)
        ->and($byDistrict[$this->second->name][$col])->toBe(73)
        ->and($byDistrict[$this->second->name][$tithe])->toBe(15)
        ->and($byDistrict[$this->zone->name.' total'][$col])->toBe(193);
    $paperSheet = implode("\n", array_map(fn ($r) => implode('|', array_filter($r, fn ($c) => $c !== null)), $book->getSheet(0)->toArray()));
    expect($paperSheet)->toContain('193')->not->toContain('731')->not->toContain('869');
});

test('one report\'s paper prints its active blocks only, in either mode (L211.1)', function () {
    $districtScope = p7bReport($this->makerere, p7bDistrictScope());
    $churchScope = p7bReport($this->second, p7bChurchScope());
    $captions = fn (array $paper) => collect($paper['blocks'])->where('kind', 'section_title')->where('caption', true)->pluck('block')->values()->all();

    $whole = $this->getJson("/api/v1/submissions/{$districtScope->id}/paper", p7bAs($this->director))->assertOk()->json('paper');
    expect($captions($whole))->toBe(['_district'])
        ->and(p7bTable($whole, 'head', '_district')['Block members'][2])->toBe('120')
        ->and(p7bCells($whole))->not->toContain('731')
        ->and(json_encode($whole))->not->toContain('Leftover Church');

    $perChurch = $this->getJson("/api/v1/submissions/{$churchScope->id}/paper", p7bAs($this->director))->assertOk()->json('paper');
    expect($captions($perChurch))->toBe(['church_903', 'church_904'])
        ->and(p7bTable($perChurch, 'head', 'church_904')['Block members'][2])->toBe('42')
        ->and(p7bCells($perChurch))->not->toContain('869')->toContain('31')
        ->and(json_encode($perChurch))->not->toContain('All churches in the district');

    // The report's PDF draws the same model.
    $this->get("/api/v1/submissions/{$churchScope->id}/pdf", p7bAs($this->director))->assertOk()->assertHeader('content-type', 'application/pdf');
});

test('a compiled report leaves out declaration, signature, sign-off and office-use sections; a declaration among numbers goes alone (L210.2, L211.6)', function () {
    $q = p7bQuarter();
    p7bReport($this->makerere, p7bDistrictScope());
    p7bReport($this->second, p7bChurchScope());
    $url = '/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled?zone={$this->zone->id}";

    $paper = $this->getJson($url, p7bAs($this->director))->assertOk()->json('paper');
    $sections = collect($paper['blocks'])->pluck('section')->filter()->unique()->values()->all();
    expect($sections)->toContain('head')->toContain('tithes')->toContain('m')->toContain('k')
        ->not->toContain('n')->not->toContain('g')->not->toContain('so')->not->toContain('sign')->not->toContain('sign_off')
        ->and(collect($paper['blocks'])->where('kind', 'sign_off')->all())->toBe([])
        ->and(collect($paper['blocks'])->contains(fn ($b) => ! empty($b['review_panel'])))->toBeFalse()
        ->and($paper['blocks'][0])->toMatchArray(['kind' => 'note', 'role' => 'compiled'])
        ->and($paper['blocks'][0]['text'])->toContain('Compiled from 2 of');
    // The counts section keeps its numbers (4 + 6) and loses its declaration tick alone.
    $k = p7bTable($paper, 'k');
    expect($k['Meetings held'][2])->toBe('10')->and($k)->not->toHaveKey('I confirm these counts');

    $gone = ['I declare that the information above is correct', 'CERTIFICATION', 'FOR CUC OFFICE USE', 'Reviewed By', 'Office Reviewer',
        'I certify this block is accurate', 'Signatures and Rubber Stamp', 'District leader signs', 'District Leader', 'Pastor Certifier', 'I confirm these counts'];
    $text = json_encode($paper, JSON_UNESCAPED_UNICODE);
    $pdf = p7bPdfText($paper);
    $book = IOFactory::load($this->get('/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled.xlsx?zone={$this->zone->id}", p7bAs($this->director))
        ->assertOk()->getFile()->getPathname());
    $sheet = implode("\n", array_map(fn ($r) => implode('|', array_filter($r, fn ($c) => $c !== null)), $book->getSheet(0)->toArray()));
    foreach ($gone as $words) {
        expect($text)->not->toContain($words)->and($pdf)->not->toContain($words)->and($sheet)->not->toContain($words);
    }
    expect($pdf)->toContain('Compiled from 2 of')->and($sheet)->toContain('Compiled from 2 of');
});

test('a matrix without stored totals is totalled from its rows, and the compiled sums are not trimmed again', function () {
    $q = p7bQuarter();
    p7bReport($this->makerere, p7bDistrictScope());
    p7bReport($this->second, p7bChurchScope());

    $paper = $this->getJson('/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled?zone={$this->zone->id}", p7bAs($this->director))->assertOk()->json('paper');
    // No report stored `_totals`: male 2 + 1 + 5 + 2, female 3 + 1 + 6 + 2; inside the blocks 11 + 7 + 8 and 5 + 2 + 3.
    expect(p7bTable($paper, 'm')['*totals*'])->toBe(['Total', '10', '12'])
        ->and(p7bTable($paper, 'tithes', '_compiled')['*totals*'])->toBe(['Total', '36']);
    // Each report was trimmed before the sum: the whole-district block (120 members) hides its 9,
    // each small church (31, 42) shows its 5. The sum (193 members) is not trimmed again.
    expect(p7bTable($paper, 'head', '_compiled')['Small church visits'][2])->toBe('10');
});

test('no giving section reaches the compile, not even for a reader of members\' giving (D2)', function () {
    $q = p7bQuarter();
    p7bReport($this->makerere, p7bDistrictScope());
    p7bReport($this->second, p7bChurchScope());
    $president = $this->makeUser('president');
    $audits = fn () => AuditLog::withoutGlobalScope('conference')->where('action', 'giving.view')->count();
    $before = $audits();

    $json = $this->getJson('/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled", p7bAs($president))->assertOk()->json();
    $book = IOFactory::load($this->get('/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled.xlsx", p7bAs($president))
        ->assertOk()->getFile()->getPathname());
    $sheets = collect($book->getAllSheets())->map(fn ($sheet) => implode("\n", array_map(fn ($r) => implode('|', array_filter($r, fn ($c) => $c !== null)), $sheet->toArray())))->implode("\n");
    $text = json_encode($json, JSON_UNESCAPED_UNICODE);
    $pdf = p7bPdfText($json['paper']);
    foreach (['Secret Block Giver', '654321', 'BLOCK GIVING', 'Top Secret Giver', '777001', 'MEMBERS GIVING', 'Top gift', 'Gift'] as $words) {
        expect($text)->not->toContain($words)->and($sheets)->not->toContain($words)->and($pdf)->not->toContain($words);
    }
    expect(collect($json['paper']['blocks'])->pluck('section')->filter()->unique()->all())->not->toContain('gv')->not->toContain('gift')
        ->and($audits())->toBe($before);
});

test('the compile keeps to the caller\'s section cut (D27, D68)', function () {
    $q = p7bQuarter();
    p7bReport($this->makerere, p7bDistrictScope());
    p7bReport($this->second, p7bChurchScope());
    $form = p7bForm();
    p7bIn(fn () => FormAudience::query()->create([
        'form_id' => $form->id, 'department_id' => Department::query()->where('key', 'women_children')->value('id'),
        'audience' => FormAudience::AUDIENCE_UNIT, 'relation' => FormAudience::RECIPIENT, 'section_key' => 'm',
    ]));
    $women = $this->makeUser('departmental_director');
    $this->postToUnit($women, 'women_children');

    $paper = $this->getJson('/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled?zone={$this->zone->id}", p7bAs($women))->assertOk()->json('paper');
    expect(collect($paper['blocks'])->pluck('section')->filter()->unique()->values()->all())->toBe(['m'])
        ->and(p7bTable($paper, 'm')['Adults'])->toBe(['Adults', '7', '9']);
    $book = IOFactory::load($this->get('/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled.xlsx?zone={$this->zone->id}", p7bAs($women))
        ->assertOk()->getFile()->getPathname());
    $header = $book->getSheet(1)->toArray(null, false, false)[0];
    expect(array_values(array_slice($header, 3)))->toBe(['Adults — Male', 'Adults — Female', 'Youth — Male', 'Youth — Female']);

    // The owner's director keeps every section.
    $owner = $this->getJson('/api/v1/forms/'.P7B_KEY."/periods/{$q->id}/compiled?zone={$this->zone->id}", p7bAs($this->director))->assertOk()->json('paper');
    expect(collect($owner['blocks'])->pluck('section')->filter()->unique()->values()->all())->toContain('head')->toContain('m')->toContain('k');
});

test('a church-level version is not compilable (422 not_compilable)', function () {
    $form = p7bIn(function () {
        $definition = ['schema_version' => 2, 'key' => 'p7_church_level', 'title' => ['en' => 'P7 CHURCH LEVEL'], 'cycle' => 'quarterly',
            'subject_level' => 'church', 'entry_mode' => 'church', 'sections' => [
                ['key' => 'a', 'title' => ['en' => 'A'], 'layout' => 'fields', 'fields' => [['key' => 'a1', 'type' => 'integer', 'label' => ['en' => 'Count']]]],
            ]];
        $form = Form::query()->create([
            'key' => 'p7_church_level', 'name' => 'P7 Church Level', 'department_id' => Department::query()->where('key', 'youth_chaplaincy_music')->value('id'),
            'cycle' => 'quarterly', 'subject_level' => 'church', 'status' => 'published', 'filler' => 'pastorate', 'requires_sign_off' => false,
        ]);
        $version = FormVersion::query()->create([
            'form_id' => $form->id, 'version' => 1, 'definition' => $definition, 'checksum' => hash('sha256', json_encode($definition)),
            'cycle' => 'quarterly', 'subject_level' => 'church', 'state' => 'published', 'published_at' => '2025-06-01 08:00:00',
        ]);
        $form->update(['current_version_id' => $version->id]);

        return $form;
    });
    $q = p7bQuarter();

    $this->getJson("/api/v1/forms/{$form->key}/periods/{$q->id}/compiled", p7bAs($this->director))
        ->assertStatus(422)->assertJsonPath('error.code', 'not_compilable')->assertJsonPath('error.message', __('cuc.errors.not_compilable'));
    $this->get("/api/v1/forms/{$form->key}/periods/{$q->id}/compiled.pdf?zone={$this->zone->id}", p7bAs($this->director))
        ->assertStatus(422)->assertJsonPath('error.code', 'not_compilable');
});

test('the compiled PDF and Excel have a per-user limit of 10 a minute (L211.7)', function () {
    $q = p7bQuarter();
    p7bReport($this->makerere, p7bDistrictScope());
    $url = '/api/v1/forms/'.P7B_KEY."/periods/{$q->id}";
    $headers = p7bAs($this->director);
    foreach (range(1, 10) as $i) {
        $this->get($url.($i % 2 ? '/compiled.xlsx' : '/assembled.xlsx').'?zone='.$this->zone->id, $headers)->assertOk();
    }
    $this->get("{$url}/compiled.pdf?zone={$this->zone->id}", $headers)->assertStatus(429)
        ->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
    // The JSON compile has its own count (L218.3): not counted here. Another user has their own count.
    $this->getJson("{$url}/compiled?zone={$this->zone->id}", $headers)->assertOk();
    $other = $this->makeUser('departmental_director');
    $this->postToUnit($other, 'youth_chaplaincy_music');
    $this->get("{$url}/compiled.xlsx?zone={$this->zone->id}", p7bAs($other))->assertOk();
});

test('the JSON compile has its own per-user limit of 30 a minute (L218.3)', function () {
    $q = p7bQuarter();
    p7bReport($this->makerere, p7bDistrictScope());
    $url = '/api/v1/forms/'.P7B_KEY."/periods/{$q->id}";
    $headers = p7bAs($this->director);
    foreach (range(1, 30) as $i) {
        $this->getJson("{$url}/compiled?zone={$this->zone->id}", $headers)->assertOk();
    }
    $this->getJson("{$url}/compiled?zone={$this->zone->id}", $headers)->assertStatus(429)
        ->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
    // The files keep their own count; another user has their own JSON count.
    $this->get("{$url}/compiled.xlsx?zone={$this->zone->id}", $headers)->assertOk();
    $other = $this->makeUser('departmental_director');
    $this->postToUnit($other, 'youth_chaplaincy_music');
    $this->getJson("{$url}/compiled?zone={$this->zone->id}", p7bAs($other))->assertOk();
});
