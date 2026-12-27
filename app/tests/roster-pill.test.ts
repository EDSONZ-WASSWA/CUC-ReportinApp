import { describe, expect, it } from 'vitest';

import { rosterPillKey } from '../src/features/reports/rosterPill';

describe('roster status pill follows the API status (L194.6)', () => {
  it('Missing only for missing; Not due yet for not_due', () => {
    expect(rosterPillKey('missing')).toBe('reports.pill_missing');
    expect(rosterPillKey('not_due')).toBe('reports.pill_not_due');
  });
  it('the other statuses keep their words', () => {
    expect(rosterPillKey('on_time')).toBe('reports.pill_on_time');
    expect(rosterPillKey('late')).toBe('reports.pill_late');
    expect(rosterPillKey('returned')).toBe('reports.pill_returned');
    expect(rosterPillKey('draft')).toBe('reports.pill_draft');
  });
});
