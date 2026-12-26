import { describe, expect, it } from 'vitest';

import { asAnswers } from '../src/features/forms/answers';

describe('answers of a report as an object', () => {
  it('turns the empty array PHP sends into an object that can hold answers', () => {
    const a = asAnswers([]);
    expect(Array.isArray(a)).toBe(false);
    (a as Record<string, unknown>).section = { campers: 40 };
    expect(JSON.parse(JSON.stringify(a))).toEqual({ section: { campers: 40 } });
  });

  it('keeps an object as it is and treats anything else as empty', () => {
    const o = { s: { n: 1 } };
    expect(asAnswers(o)).toBe(o);
    expect(asAnswers(null)).toEqual({});
    expect(asAnswers(undefined)).toEqual({});
  });

});
