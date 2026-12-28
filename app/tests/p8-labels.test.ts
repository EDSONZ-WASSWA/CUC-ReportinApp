import { describe, expect, it } from 'vitest';

import { shortQuarter, trunc } from '../src/features/dashboards/labels';

describe('dashboard labels (L232.5)', () => {
  it('shortens a quarter and leaves anything else', () => {
    expect(shortQuarter(' Q3 2026 ')).toBe("Q3 '26");
    expect(shortQuarter('June 2026')).toBe('June 2026');
  });
  it('cuts a long name only', () => {
    expect(trunc('Makerere')).toBe('Makerere');
    expect(trunc('Kireka Hill and Namugongo')).toBe('Kireka Hill…');
    expect(trunc('Kagugube', 5)).toBe('Kagu…');
  });
});
