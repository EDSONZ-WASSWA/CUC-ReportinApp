import { describe, expect, it } from 'vitest';

import { summarizeFormula } from '../src/features/builder/formulaSummary';
import { allKeys, describeIssuePath, labelMap, suggestKey, uniqueKey } from '../src/features/builder/keys';
import { generateSampleAnswers } from '../src/features/builder/sampleAnswers';
import type { FormDefinition } from '../src/features/forms/types';

const definition: FormDefinition = {
  key: 'demo_q',
  title: { en: 'Demo' },
  cycle: 'quarterly',
  subject_level: 'district',
  sections: [
    {
      key: 'a', layout: 'table',
      columns: [{ key: 'no' }, { key: 'indicator' }, { key: 'value' }],
      rows: [
        { key: 'a1', label: { en: 'Schools' }, type: 'integer', required: true },
        { key: 'a2', label: { en: 'Members' }, type: 'integer' },
        { key: 'a_total', label: { en: 'Total' }, type: 'integer', calc: '$a1 + $a2' },
      ],
    },
    {
      key: 'n', layout: 'narrative',
      fields: [{ key: 'n_text', type: 'long_text', label: { en: 'Notes' }, required: true }],
    },
  ],
};

describe('plain-language formula summary', () => {
  const labelOf = (k: string) => labelMap(definition).get(k);

  it('summarises arithmetic with labels', () => {
    const { text, error } = summarizeFormula('$a1 + $a2', labelOf);
    expect(error).toBeNull();
    expect(text).toBe('Schools (a1) plus Members (a2)');
  });

  it('summarises functions and comparisons', () => {
    expect(summarizeFormula('pct($a, $b)').text).toBe('a as a percentage of b');
    expect(summarizeFormula('sum($a1, $a2, 3)').text).toContain('the sum of');
    expect(summarizeFormula('$a1 > $a2').text).toContain('is greater than');
    expect(summarizeFormula('if($x = 0, 1, 2)').text).toBe('if x equals 0 then 1, otherwise 2');
  });

  it('reports parse errors', () => {
    expect(summarizeFormula('sum(').error).toBeTruthy();
  });
});

describe('key helpers', () => {
  it('suggests slugs and guarantees uniqueness', () => {
    expect(suggestKey('Bible Studies Conducted!')).toBe('bible_studies_conducted');
    const taken = allKeys(definition);
    expect(taken.has('a1')).toBe(true);
    expect(uniqueKey('a1', taken)).toBe('a1_2');
    expect(uniqueKey('new_key', taken)).toBe('new_key');
  });

  it('maps server issue paths to readable locations', () => {
    expect(describeIssuePath('sections[0].rows[2].calc', definition)).toBe('Section a · rows a_total · calc');
    expect(describeIssuePath('sections[1].key', definition)).toBe('Section n · key');
    expect(describeIssuePath('cycle', definition)).toBe('cycle');
  });
});

describe('sample answers', () => {
  it('generates values for input fields and skips calculated/readonly kinds', () => {
    const answers = generateSampleAnswers(definition);
    const a = answers.a as Record<string, unknown>;
    expect(a.a1).toBe(5);
    expect(a.a_total).toBeUndefined(); // calc fields are not sampled — the evaluator computes them
    expect((answers.n as Record<string, unknown>).n_text).toBe('Sample entry');
  });
});
