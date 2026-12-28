import { describe, expect, it } from 'vitest';

import {
  ALL_DEPARTMENTS, defaultDeptFilters, forForm, rosterExportPath, rosterPath, type RosterEntry, type RosterZone,
} from '../src/features/reports/departmentModel';
import { routedItems, sectionList, type RoutedOffice } from '../src/features/reports/routed';
import { waiverBody } from '../src/features/reports/waive';

const filters = defaultDeptFilters({ year: 2026, month: 12 });
const query = (path: string) => Object.fromEntries(new URLSearchParams(path.split('?')[1]));

describe('the officer roster (L225)', () => {
  it('starts with "My office" and the current quarter', () => {
    expect(rosterPath(filters, 'received')).toBe('submissions/roster?unit=received&quarter=2026-Q4');
  });

  it('"All departments" sends neither a unit nor a department', () => {
    expect(query(rosterPath({ ...filters, department: ALL_DEPARTMENTS }, 'received'))).toEqual({ quarter: '2026-Q4' });
    expect(query(rosterPath({ ...filters, department: 'youth' }, 'received'))).toEqual({ department: 'youth', quarter: '2026-Q4' });
  });

  it('exports the same query, and nothing for late only', () => {
    const f = { ...filters, zone: 3, status: 'submitted' as const, span: 'm12' };
    expect(rosterExportPath(f, 'received')).toBe(rosterPath(f, 'received').replace('roster?', 'roster.xlsx?'));
    expect(query(rosterPath(f, 'received'))).toEqual({ unit: 'received', month: '2026-12', zone: '3', status: 'sent,late' });
    expect(rosterExportPath({ ...filters, status: 'late' }, 'received')).toBeNull();
    expect(query(rosterPath({ ...filters, status: 'late' }, 'received')).status).toBe('late');
  });

  it('counts a waived entry as waived only, when the app counts (L230.1)', () => {
    const entry = (status: RosterEntry['status'], extra: Partial<RosterEntry> = {}): RosterEntry => ({
      form: { id: 1, key: 'f', title: 'F' }, period: { id: 4, label: 'Q4 2026', due_on: '2027-01-05' }, status, returned: false, submission_id: null, ...extra,
    });
    const zones: RosterZone[] = [{
      id: 1, code: 'KLA', name: 'Kampala', type: 'zone', counts: { expected: 0, sent: 0, late: 0, not_submitted: 0, not_due: 0 }, forms: [],
      districts: [{ id: 7, name: 'Makerere', counts: { expected: 0, sent: 0, late: 0, not_submitted: 0, not_due: 0 }, forms: [
        entry('sent'), entry('not_submitted', { returned: true }), entry('not_submitted', { waiver: { id: 2, reason: 'x', by: null, at: null } }),
      ] }],
    }];
    expect(forForm(zones, 'f')[0]!.counts).toEqual({ expected: 2, sent: 1, late: 0, not_submitted: 1, not_due: 0, waived: 1, returned: 1 });
  });
});

describe('routed cards (L224)', () => {
  const counts = { expected: 1, sent: 0, late: 0, not_submitted: 1, not_due: 0, waived: 0, returned: 0 };
  const office = (id: number, owns: boolean, forms: string[]): RoutedOffice => ({
    unit: { id, key: `u${id}`, name: `Office ${id}`, kind: 'office' }, owns_published_form: owns,
    cards: forms.map((key) => ({ form: { key, title: key, cycle: 'quarterly' }, sections: null, period: null, counts, latest: [] })),
  });

  it('gives one card per form, and the "not ready yet" card to an office that owns no published form', () => {
    expect(routedItems([office(1, true, ['a', 'b'])]).map((i) => i.kind)).toEqual(['card', 'card']);
    const treasurer = routedItems([office(2, false, ['district_monthly'])]);
    expect(treasurer.map((i) => i.kind)).toEqual(['card', 'not_ready']);
    expect(treasurer[1]).toMatchObject({ office: 'Office 2' });
    expect(routedItems([])).toEqual([]);
  });

  it('names the sections an office receives', () => {
    expect(sectionList(['a', 'e'])).toBe('A, E');
    expect(sectionList(null)).toBe('');
  });
});

describe('waiving (L225.5)', () => {
  const entry = { form: { id: 5 }, period: { id: 4 } };
  it('sends the entry, its subject and the reason', () => {
    expect(waiverBody(entry, { type: 'district', id: 7 }, '  In transition ')).toEqual({ form_id: 5, period_id: 4, subject_type: 'district', subject_id: 7, reason: 'In transition' });
  });
  it('waits for a reason of 3 to 500 characters and a form id', () => {
    expect(waiverBody(entry, { type: 'zone', id: 1 }, 'ab')).toBeNull();
    expect(waiverBody(entry, { type: 'zone', id: 1 }, 'a'.repeat(501))).toBeNull();
    expect(waiverBody({ form: {}, period: { id: 4 } }, { type: 'zone', id: 1 }, 'reason')).toBeNull();
  });
});
