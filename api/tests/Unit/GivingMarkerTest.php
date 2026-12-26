<?php

use App\Forms\GivingMarker;

/**
 * Phase 5, L164 (D2): which elements keep a published giving marker. A table is the section's own
 * (its rows and columns are keyed inside it); scalar fields, items and table rows are form-wide,
 * inner block sections included.
 */
function gmLabel(string $text): array
{
    return ['en' => $text];
}

function gmDefinition(array $sections): array
{
    return ['schema_version' => 2, 'key' => 'gm', 'title' => gmLabel('GM'), 'cycle' => 'monthly', 'sections' => $sections];
}

test('a table keeps the marker by its section key; its rows and columns are its own', function () {
    $matrix = ['key' => 'm', 'title' => gmLabel('M'), 'layout' => 'matrix', 'personal_data' => 'giving',
        'rows' => [['key' => 'r1', 'label' => gmLabel('R1')]], 'columns' => [['key' => 'amt', 'label' => gmLabel('Amount'), 'type' => 'currency']]];
    $published = [gmDefinition([$matrix])];

    $unmarked = $matrix;
    unset($unmarked['personal_data']);
    expect(GivingMarker::removed($published, gmDefinition([$unmarked])))->toBe([[
        'path' => 'sections[0].personal_data', 'code' => 'giving_marker_removed',
        'message' => 'this section must keep personal_data "giving": it keeps elements of a giving section of a published version (m)',
        'severity' => 'error', 'meta' => ['keys' => ['m']],
    ]]);

    // A new table under another key with the same row and column keys is a new section (D45 moves nothing into it).
    $renamed = $unmarked;
    $renamed['key'] = 'm2';
    expect(GivingMarker::removed($published, gmDefinition([$renamed])))->toBe([]);
});

test('fields of inner block sections and rows of a fixed table are followed by key', function () {
    $blocks = ['key' => 'blk', 'title' => gmLabel('Per church'), 'layout' => 'blocks', 'personal_data' => 'giving', 'block_sections' => [
        ['key' => 'inner', 'title' => gmLabel('Inner'), 'layout' => 'fields', 'fields' => [['key' => 'pledge', 'type' => 'integer', 'label' => gmLabel('Pledge')]]],
    ]];
    $table = ['key' => 't', 'title' => gmLabel('T'), 'layout' => 'table', 'personal_data' => 'giving',
        'rows' => [['type' => 'heading', 'label' => gmLabel('H')], ['key' => 'tr1', 'type' => 'integer', 'label' => gmLabel('Row 1')]]];
    $published = [gmDefinition([$blocks]), gmDefinition([$blocks, $table])];

    $draft = gmDefinition([
        ['key' => 'other', 'title' => gmLabel('Other'), 'layout' => 'fields', 'fields' => [['key' => 'pledge', 'type' => 'integer', 'label' => gmLabel('Pledge')]]],
        ['key' => 'rows', 'title' => gmLabel('Rows'), 'layout' => 'table', 'rows' => [['key' => 'tr1', 'type' => 'integer', 'label' => gmLabel('Row 1')]]],
        ['key' => 't', 'title' => gmLabel('T'), 'layout' => 'table', 'personal_data' => 'giving', 'rows' => [['type' => 'heading', 'label' => gmLabel('H')]]],
    ]);
    $issues = GivingMarker::removed($published, $draft);
    expect(array_column($issues, 'path'))->toBe(['sections[0].personal_data', 'sections[1].personal_data'])
        ->and(array_column(array_column($issues, 'meta'), 'keys'))->toBe([['pledge'], ['tr1']]);

    // Nothing was ever marked: nothing to keep.
    expect(GivingMarker::removed([gmDefinition([['key' => 'a', 'layout' => 'fields', 'fields' => []]])], $draft))->toBe([]);
});
