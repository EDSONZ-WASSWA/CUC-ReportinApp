<?php

use App\Forms\Checks;
use App\Forms\Definition;

/** Declared min/max on inputs become error violations; blanks and in-range values do not. */
function rangeDefinition(): Definition
{
    return new Definition([
        'key' => 'range_test',
        'cycle' => 'quarterly',
        'sections' => [
            [
                'key' => 's',
                'layout' => 'fields',
                'fields' => [
                    ['key' => 'n', 'label' => ['en' => 'Count'], 'type' => 'integer', 'min' => 0, 'max' => 10],
                ],
            ],
            [
                'key' => 'grid',
                'layout' => 'church_table',
                'columns' => [
                    ['key' => 'c', 'label' => ['en' => 'Members'], 'type' => 'integer', 'min' => 0],
                ],
            ],
        ],
    ]);
}

test('a scalar value below min is an error violation', function () {
    $violations = Checks::evaluate(rangeDefinition(), ['s' => ['n' => -3]]);

    expect($violations)->toHaveCount(1)
        ->and($violations[0]['id'])->toBe('range-min')
        ->and($violations[0]['severity'])->toBe('error');
});

test('a scalar value above max is an error violation', function () {
    $violations = Checks::evaluate(rangeDefinition(), ['s' => ['n' => 99]]);

    expect($violations)->toHaveCount(1)
        ->and($violations[0]['id'])->toBe('range-max');
});

test('blank and in-range values are exempt', function () {
    expect(Checks::evaluate(rangeDefinition(), ['s' => ['n' => null]]))->toBeEmpty()
        ->and(Checks::evaluate(rangeDefinition(), ['s' => ['n' => 5]]))->toBeEmpty()
        ->and(Checks::evaluate(rangeDefinition(), []))->toBeEmpty();
});

test('a negative church-table cell violates its column min', function () {
    $violations = Checks::evaluate(rangeDefinition(), [
        'grid' => ['church_1' => ['_church_id' => 1, 'c' => -1]],
    ]);

    expect($violations)->toHaveCount(1)
        ->and($violations[0]['id'])->toBe('range-min')
        ->and($violations[0]['row'])->toBe('church_1');
});
