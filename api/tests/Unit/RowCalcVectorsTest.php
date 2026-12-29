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
 * runs through the app's calculator. `expect` lists dotted paths into the recalculated answers.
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
            expect(Arr::has($out, $path))->toBeTrue("{$path} must exist");
            $actual = Arr::get($out, $path);
            // JSON has one number type: 50 and 50.0 are the same figure, a string is not.
            is_int($expected) || is_float($expected)
                ? expect($actual)->toBeNumeric($path)->not->toBeString($path)->and($actual + 0)->toEqual($expected, $path)
                : expect($actual)->toBe($expected, $path);
        }
    });
}
