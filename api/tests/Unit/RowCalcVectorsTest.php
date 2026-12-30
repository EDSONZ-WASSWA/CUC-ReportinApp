<?php

use App\Forms\Calculator;
use App\Forms\Definition;
use Illuminate\Support\Arr;

/*
 * L325: inside a table row, a column of that table is read from that row only; a blank or missing
 * cell is blank, never another row's, `_totals`' or anyone else's value, and a one-name reference
 * never reads inside a table, whatever its stored shape. L326.3: a field that reads a table reads it
 * after the table is recalculated, wherever it sits.
 *
 * The cases are the shared fixture tests/row-calc-vectors.json at the repository root, which Vitest
 * runs through the app's calculator. `expect` lists dotted paths into the recalculated answers;
 * "absent" means the key must not exist.
 */

/** @return array{definition: array<string, mixed>, cases: list<array<string, mixed>>} */
function rowCalcVectors(): array
{
    $data = json_decode(file_get_contents(dirname(__DIR__, 3).'/tests/row-calc-vectors.json'), true);
    expect($data)->toBeArray('tests/row-calc-vectors.json must be valid JSON')
        ->and($data['cases'] ?? [])->not->toBeEmpty();

    return $data;
}

/** The fixture's definition as the engine loads a published form (the fixture carries only what the cases need). */
function rowCalcDefinition(): Definition
{
    return new Definition([
        'schema_version' => 2, 'key' => 'row_calc', 'title' => ['en' => 'ROW CALC'],
        'cycle' => 'weekly', 'subject_level' => 'church', 'entry_mode' => 'church',
        ...rowCalcVectors()['definition'],
    ]);
}

foreach (rowCalcVectors()['cases'] as $case) {
    test('row-calc vector: '.$case['name'], function () use ($case) {
        $out = Calculator::recalculate(rowCalcDefinition(), $case['answers']);

        expect($case['expect'])->not->toBeEmpty();
        foreach ($case['expect'] as $path => $expected) {
            // "absent" means the key must not exist (a column with no figure has no total, L330.3).
            if ($expected === 'absent') {
                expect(Arr::has($out, $path))->toBeFalse("{$path} must not exist");

                continue;
            }
            expect(Arr::has($out, $path))->toBeTrue("{$path} must exist");
            $actual = Arr::get($out, $path);
            // JSON has one number type: 50 and 50.0 are the same figure, a string is not.
            is_int($expected) || is_float($expected)
                ? expect($actual)->toBeNumeric($path)->not->toBeString($path)->and($actual + 0)->toEqual($expected, $path)
                : expect($actual)->toBe($expected, $path);
        }
    });
}

// The server's own case (L330.5): the field search never enters a table inside a block.
test('a one-name reference outside the blocks never reads a table inside a block, with or without _totals (L330.5)', function () {
    $definition = new Definition([
        'schema_version' => 2, 'key' => 'block_calc', 'title' => ['en' => 'BLOCK CALC'],
        'cycle' => 'quarterly', 'subject_level' => 'district', 'entry_mode' => 'district',
        'sections' => [
            ['key' => 'main', 'layout' => 'fields', 'fields' => [['key' => 'outer', 'type' => 'calculated', 'calc' => '$m1', 'blank_as_zero' => true]]],
            ['key' => 'church', 'layout' => 'blocks', 'block_sections' => [
                ['key' => 'grid', 'layout' => 'matrix', 'columns' => [['key' => 'm1', 'type' => 'integer', 'total' => 'sum']], 'rows' => [['key' => 'r1']]],
            ]],
        ],
    ]);

    foreach ([['r1' => ['m1' => 5]], ['r1' => ['m1' => 5], '_totals' => ['m1' => 5]]] as $grid) {
        $out = Calculator::recalculate($definition, ['church' => ['church_1' => ['grid' => $grid]]]);
        expect($out['main']['outer'])->toBe(0)
            ->and($out['church']['church_1']['grid']['_totals']['m1'])->toBe(5);
    }
});

// The server's own case (L333): an empty table (`[]`) never stands in for a field of the same name.
test('a field and a block table with the same name: the empty table never answers for the field, in the block or from outside (L333)', function () {
    $definition = new Definition([
        'schema_version' => 2, 'key' => 'block_names', 'title' => ['en' => 'BLOCK NAMES'],
        'cycle' => 'quarterly', 'subject_level' => 'district', 'entry_mode' => 'district',
        'sections' => [
            ['key' => 'main', 'layout' => 'fields', 'fields' => [['key' => 'outer', 'type' => 'calculated', 'calc' => '$items', 'blank_as_zero' => true]]],
            ['key' => 'church', 'layout' => 'blocks', 'block_sections' => [
                ['key' => 'head', 'layout' => 'fields', 'fields' => [
                    ['key' => 'items', 'type' => 'integer'],
                    ['key' => 'double', 'type' => 'calculated', 'calc' => '$items * 2', 'blank_as_zero' => true],
                ]],
                ['key' => 'items', 'layout' => 'repeating_table', 'columns' => [['key' => 'name', 'type' => 'text']]],
            ]],
        ],
    ]);

    $out = Calculator::recalculate($definition, ['church' => ['church_1' => ['items' => [], 'head' => ['items' => 4]]]]);
    expect($out['church']['church_1']['head']['double'])->toBe(8)
        ->and($out['main']['outer'])->toBe(4)
        ->and($out['church']['church_1']['items'])->toBe([]);
});
