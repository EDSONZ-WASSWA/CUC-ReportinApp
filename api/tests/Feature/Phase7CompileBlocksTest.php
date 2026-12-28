<?php

use App\Models\Department;
use App\Models\District;
use App\Models\Form;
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
 * Excel Districts sheet and one report's own paper.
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
function p7bBlock(string $name, int $members, int $tithe, int $offering): array
{
    return ['_church_name' => $name, 'head' => ['members' => $members],
        'tithes' => ['tithe' => ['amount' => $tithe], 'offering' => ['amount' => $offering]],
        'gift' => ['giver' => 'Secret Block Giver', 'gift_amount' => 654321], 'sign' => ['declaration' => true]];
}

/** Sent as whole district (120 members), with per-church blocks left over (731 each). */
function p7bDistrictScope(): array
{
    return [
        '_meta' => ['scope' => 'district'],
        'church' => [
            '_district' => p7bBlock('All churches in the district', 120, 11, 5),
            'church_901' => p7bBlock('Leftover Church A', 731, 731, 731),
            'church_902' => p7bBlock('Leftover Church B', 731, 731, 731),
        ],
        'm' => ['r1' => ['male' => 2, 'female' => 3], 'r2' => ['male' => 1, 'female' => 1]],
        'k' => ['k1' => 4, 'k_confirm' => true],
        'n' => ['n_name' => 'Pastor Certifier', 'n_declaration' => true],
        'g' => ['reviewed_by' => 'Office Reviewer'],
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
