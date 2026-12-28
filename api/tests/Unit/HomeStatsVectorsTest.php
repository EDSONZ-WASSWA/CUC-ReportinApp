<?php

use App\Services\Forms\HomeStats;

/**
 * The shared Home statistics vectors (tests/home-stats-vectors.json at the repository root, L198):
 * the server's checks give exactly the refusal each case expects; the app's checks run the same file.
 */
function homeStatsVectors(): array
{
    $data = json_decode(file_get_contents(dirname(__DIR__, 3).'/tests/home-stats-vectors.json'), true);
    expect($data)->not->toBeNull('tests/home-stats-vectors.json must be valid JSON');

    return $data;
}

foreach (homeStatsVectors()['cases'] as $case) {
    test('home stats vector: '.$case['name'], function () use ($case) {
        $fields = HomeStats::fieldsFrom([homeStatsVectors()['definition']]);

        expect(HomeStats::problem($fields, $case['stats']))->toBe($case['expect']);
    });
}
