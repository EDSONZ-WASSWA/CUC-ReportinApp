/**
 * L325: inside a table row, a column of that table reads from that row only, as on the server.
 * The cases are the shared fixture tests/row-calc-vectors.json at the repository root.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

import { describe, expect, it } from 'vitest';

import { asAnswers } from '../src/features/forms/answers';
import { recalculate } from '../src/features/forms/calc';
import type { Answers, SectionDef } from '../src/features/forms/types';

type Case = { name: string; answers: Answers; expect: Record<string, unknown> };
const data = JSON.parse(readFileSync(resolve(__dirname, '../../tests/row-calc-vectors.json'), 'utf8')) as {
  definition: { sections: SectionDef[] };
  cases: Case[];
};

function at(answers: Answers, path: string): unknown {
  return path.split('.').reduce<unknown>((o, k) => (o && typeof o === 'object' ? (o as Record<string, unknown>)[k] : undefined), answers);
}

describe('a row reads only its own cells (shared fixture)', () => {
  for (const c of data.cases) {
    it(c.name, () => {
      // As the app loads answers (L326.1), then the calculator, as on a treasury form.
      const answers = asAnswers(JSON.parse(JSON.stringify(c.answers)), data.definition) as Answers;
      recalculate(data.definition.sections, answers, { across: {} });
      for (const [path, want] of Object.entries(c.expect)) {
        if (want === 'absent') expect(at(answers, path), path).toBeUndefined();
        else expect(at(answers, path), path).toBe(want);
      }
    });
  }
});
