/**
 * Runs the shared formula test vectors (tests/formula-vectors.json at the repository
 * root) against the TypeScript implementation. The PHP suite runs the same file;
 * a vector that passes in one language and fails in the other is a bug in one of them.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

import { describe, expect, it } from 'vitest';

import { createArrayContext, evaluateString } from '../src/lib/formula/evaluator';

type Vector = {
  name: string;
  expr: string;
  values?: Record<string, unknown>;
  prev?: Record<string, unknown>;
  church_counts?: Record<string, number>;
  stats_metrics?: Record<string, unknown>;
  monthly_sums?: Record<string, unknown>;
  expect: unknown;
};

const vectorsPath = resolve(__dirname, '../../tests/formula-vectors.json');
const { vectors } = JSON.parse(readFileSync(vectorsPath, 'utf8')) as { vectors: Vector[] };

describe('formula vectors (shared with PHP)', () => {
  for (const vector of vectors) {
    it(vector.name, () => {
      const context = createArrayContext(vector.values ?? {}, vector.prev ?? {}, vector.church_counts ?? {}, vector.stats_metrics ?? {}, vector.monthly_sums ?? {});
      const expected = vector.expect;

      if (expected && typeof expected === 'object' && !Array.isArray(expected) && (expected as { error?: boolean }).error) {
        expect(() => evaluateString(vector.expr, context)).toThrow();
        return;
      }

      const result = evaluateString(vector.expr, context);
      if (typeof expected === 'number') {
        expect(typeof result).toBe('number');
        expect(Math.abs((result as number) - expected)).toBeLessThan(1e-9);
      } else {
        expect(result).toBe(expected);
      }
    });
  }
});
