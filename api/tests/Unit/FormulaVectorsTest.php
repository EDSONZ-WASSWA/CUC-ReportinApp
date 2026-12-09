<?php

use App\Forms\Formula\ArrayContext;
use App\Forms\Formula\Evaluator;
use App\Forms\Formula\FormulaException;

/**
 * The shared formula test vectors (tests/formula-vectors.json at the repository root)
 * must pass identically in the PHP and TypeScript implementations — docs/formula-spec.md.
 */
function formulaVectors(): array
{
    $path = dirname(__DIR__, 3).'/tests/formula-vectors.json';
    $data = json_decode(file_get_contents($path), true);
    expect($data)->not->toBeNull('tests/formula-vectors.json must be valid JSON');

    return $data['vectors'];
}

foreach (formulaVectors() as $vector) {
    test('formula vector: '.$vector['name'], function () use ($vector) {
        $context = new ArrayContext(
            $vector['values'] ?? [],
            $vector['prev'] ?? [],
            $vector['church_counts'] ?? [],
            $vector['stats_metrics'] ?? [],
            $vector['monthly_sums'] ?? [],
        );

        $expect = $vector['expect'];
        if (is_array($expect) && ($expect['error'] ?? false)) {
            expect(fn () => Evaluator::evaluateString($vector['expr'], $context))->toThrow(FormulaException::class);

            return;
        }

        $result = Evaluator::evaluateString($vector['expr'], $context);
        if (is_int($expect) || is_float($expect)) {
            expect($result)->toBeNumeric()
                ->and(abs($result - $expect))->toBeLessThan(1e-9, "expected {$expect}, got ".var_export($result, true));
        } else {
            expect($result)->toBe($expect);
        }
    });
}
