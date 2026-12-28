import { describe, expect, it } from 'vitest';

import { entryPill } from '../src/features/reports/departmentModel';
import { waiveState } from '../src/features/reports/waive';

const waiver = { id: 9, reason: 'District in transition', by: { id: 2, name: 'Pr. K' }, at: '2026-10-02T08:00:00Z' };

describe('the waive control (L225.5)', () => {
  it('shows only on an unsent entry the server says the caller may waive', () => {
    expect(waiveState({ status: 'not_submitted', can_waive: true })).toEqual({ kind: 'can_waive', inPanel: false });
    expect(waiveState({ status: 'not_submitted', can_waive: false })).toEqual({ kind: 'none' });
    expect(waiveState({ status: 'not_submitted' })).toEqual({ kind: 'none' });
    for (const status of ['sent', 'late']) expect(waiveState({ status, can_waive: true }), status).toEqual({ kind: 'none' });
  });

  it('keeps the control of a not-due entry in its panel, off the row (L235.5)', () => {
    expect(waiveState({ status: 'not_due', can_waive: true })).toEqual({ kind: 'can_waive', inPanel: true });
    expect(waiveState({ status: 'not_due', can_waive: false })).toEqual({ kind: 'none' });
  });

  it('a waived entry carries its reason, and undo only for who may', () => {
    expect(waiveState({ status: 'not_submitted', can_waive: true, waiver })).toEqual({ kind: 'waived', waiverId: 9, reason: 'District in transition', canUndo: true });
    expect(waiveState({ status: 'not_submitted', waiver })).toMatchObject({ kind: 'waived', canUndo: false });
  });

  it('reads "Waived", never "Not submitted"', () => {
    expect(entryPill({ status: 'not_submitted', returned: false, waiver })).toEqual({ tone: 'draft', key: 'reports.entry_waived' });
    expect(entryPill({ status: 'not_submitted', returned: true, waiver }).key).toBe('reports.entry_waived');
    expect(entryPill({ status: 'not_submitted', returned: false, waiver: null }).key).toBe('reports.entry_not_submitted');
  });
});
