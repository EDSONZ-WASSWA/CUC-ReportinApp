<?php

use App\Forms\Calculator;
use App\Forms\Checks;
use App\Forms\Completeness;
use App\Forms\Definition;

/**
 * D87: youth_q item 4. Services held (4a, 4b) and persons by club (invested, inducted, with a total
 * row); the membership matrix is item 3. Its checks are warnings only: persons without a service,
 * more persons in a club than its members in item 3, Master Guides and Senior Youth Leaders above
 * item 2.
 */
function yqDefinition(): Definition
{
    return new Definition(json_decode(file_get_contents(database_path('forms/youth_q.json')), true, flags: JSON_THROW_ON_ERROR));
}

/** A complete report whose figures agree; `$change` replaces parts of it. */
function yqAnswers(array $change = []): array
{
    return array_replace_recursive([
        'a' => ['a1' => 12, 'a2' => 8],
        'a_membership' => [
            'adventurer' => ['male' => 10, 'female' => 12], 'pathfinder' => ['male' => 15, 'female' => 18],
            'ambassador' => ['male' => 6, 'female' => 9], 'young_adult' => ['male' => 11, 'female' => 14],
        ],
        'a_services' => ['a4a' => 2, 'a4b' => 1],
        'a_persons' => [
            'adventurers' => ['invested' => 6, 'inducted' => 4], 'pathfinders' => ['invested' => 9, 'inducted' => 5],
            'ambassadors' => ['invested' => 3, 'inducted' => 2], 'mg_syl' => ['invested' => 2, 'inducted' => 1],
        ],
        'b' => ['b1' => 3, 'b2' => 140, 'b3' => 7], 'c' => ['c1' => 4, 'c2' => 5], 'd' => ['d1' => 9, 'd2' => 2, 'd3' => 3],
    ], $change);
}

/** @return list<string> the ids of the item 4 checks that fire */
function yqFired(array $answers): array
{
    $definition = yqDefinition();
    $violations = Checks::evaluate($definition, Calculator::recalculate($definition, $answers));
    foreach ($violations as $violation) {
        expect($violation['severity'])->toBe('warning'); // never an error (D87)
    }

    return array_values(array_filter(array_column($violations, 'id'), fn ($id) => str_starts_with($id, 'yq-4-')));
}

test('item 3 is the membership matrix and item 4 has the services held and the persons by club, with a total row', function () {
    $definition = yqDefinition();
    $sections = collect($definition->sections())->keyBy('key');
    expect($sections->keys()->all())->toBe(['a', 'a_membership', 'a_services', 'a_persons', 'b', 'c', 'd'])
        ->and(array_column($sections['a']['rows'], 'key'))->toBe(['a1', 'a2'])
        ->and($sections['a_membership']['letter'])->toBe('3')
        ->and($sections['a_services']['letter'])->toBe('4')
        ->and($sections['a_services']['title']['en'])->toBe('Investitures and Inductions held including the number')
        ->and(array_column($sections['a_services']['rows'], 'no', 'key'))->toBe(['a4a' => '4a', 'a4b' => '4b'])
        ->and(array_column($sections['a_persons']['rows'], 'key'))->toBe(['adventurers', 'pathfinders', 'ambassadors', 'mg_syl'])
        ->and(array_column($sections['a_persons']['columns'], 'total', 'key'))->toBe(['invested' => 'sum', 'inducted' => 'sum']);

    $answers = Calculator::recalculate($definition, yqAnswers());
    expect($answers['a_persons']['_totals'])->toMatchArray(['invested' => 20, 'inducted' => 12])
        ->and(Completeness::measure($definition, $answers)['missing'])->toBe([]);
    // Every figure is required, zero allowed: a blank persons cell keeps the report from being sent.
    $blank = yqAnswers();
    unset($blank['a_persons']['mg_syl']['inducted']);
    expect(Completeness::measure($definition, Calculator::recalculate($definition, $blank))['missing'])->not->toBe([]);
});

test('figures that agree raise no item 4 warning, and blank figures raise none either', function () {
    expect(yqFired(yqAnswers()))->toBe([])
        ->and(yqFired(yqAnswers(['a_services' => ['a4a' => 0, 'a4b' => 0], 'a_persons' => array_fill_keys(['adventurers', 'pathfinders', 'ambassadors', 'mg_syl'], ['invested' => 0, 'inducted' => 0])])))->toBe([])
        ->and(yqFired(['a_persons' => ['adventurers' => ['invested' => 4]]]))->toBe([]);
});

test('persons without a service, more persons than a club has members, and more leaders than item 2 are warnings', function () {
    // Invested and inducted persons, but no service of either kind.
    expect(yqFired(yqAnswers(['a_services' => ['a4a' => 0, 'a4b' => 0]])))
        ->toBe(['yq-4-invested-no-service', 'yq-4-inducted-no-service']);
    // More Pathfinders inducted than the club's 33 members; more Ambassadors invested than its 15.
    expect(yqFired(yqAnswers(['a_persons' => ['pathfinders' => ['inducted' => 34], 'ambassadors' => ['invested' => 16]]])))
        ->toBe(['yq-4-pathfinder-members', 'yq-4-ambassador-members']);
    // Adventurers: 22 members, 22 invested is fine, 23 is not.
    expect(yqFired(yqAnswers(['a_persons' => ['adventurers' => ['invested' => 22]]])))->toBe([])
        ->and(yqFired(yqAnswers(['a_persons' => ['adventurers' => ['invested' => 23]]])))->toBe(['yq-4-adventurer-members']);
    // Master Guides and Senior Youth Leaders are counted against item 2 (8), not the membership matrix.
    expect(yqFired(yqAnswers(['a_persons' => ['mg_syl' => ['inducted' => 9]]])))->toBe(['yq-4-mg-syl-leaders']);
});
