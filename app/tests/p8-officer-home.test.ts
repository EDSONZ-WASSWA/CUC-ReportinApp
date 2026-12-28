import { describe, expect, it } from 'vitest';

import type { Dashboard } from '../src/features/dashboards/api';
import { OFFICER_CARDS, placeBars, placeLine, targetKey, unavailable } from '../src/features/dashboards/officerCards';
import { hasEarlier } from '../src/lib/compare';

const base = { role_view: 'conference', period_summaries: [], kpis: [] } as Dashboard;
const at = (level: 'conference' | 'zone' | 'district' | 'church', rest: Partial<Dashboard>): Dashboard =>
  ({ ...base, ...rest, context: { period: null, zone: null, periods: [], zones: [], level } });

describe('officer Home (L223)', () => {
  it('shows membership, tithe, reports and baptisms', () => {
    expect([...OFFICER_CARDS]).toEqual(['membership', 'tithe', 'reports_submitted', 'baptisms']);
  });

  it('labels each figure with the place it covers, and says when one church has none', () => {
    expect(placeLine({ place: { type: 'conference', id: null, name: null } })).toEqual({ key: 'dashboard.place_conference' });
    expect(placeLine({ place: { type: 'district', id: 7, name: 'Makerere' } })).toEqual({ key: 'dashboard.place_district', vars: { name: 'Makerere' } });
    expect(placeLine({})).toBeNull();
    expect(unavailable({ available: false })).toBe(true);
    expect(unavailable({})).toBe(false);
  });

  const data = {
    tithe_by_zone: [{ zone_id: 1, code: 'KLA', name: 'Kampala', received: 10, remitted: 8 }],
    tithe_by_district: [{ district_id: 7, name: 'Makerere', received: 5, remitted: 4 }],
    tithe_by_church: [{ church_id: 90, name: 'Kikoni', received: 2, remitted: 1 }],
    membership_by_zone: [{ zone_id: 1, code: 'KLA', name: 'Kampala', membership: 300, share_pct: 100 }],
    membership_by_district: [{ district_id: 7, name: 'Makerere', membership: 100 }, { district_id: 8, name: 'Nsambya', membership: 0 }],
    membership_by_church: [{ church_id: 90, name: 'Kikoni', membership: 40 }],
  } as Partial<Dashboard>;

  it('draws bars by zone, district or church with the place, and none for one church', () => {
    expect(placeBars(at('conference', data))).toMatchObject({ by: 'zone', tithe: [{ label: 'KLA', received: 10 }], membership: [{ membership: 300 }] });
    expect(placeBars(at('zone', data))).toMatchObject({ by: 'district', tithe: [{ label: 'Makerere' }], membership: [{ label: 'Makerere' }] });
    expect(placeBars(at('zone', data))!.membership).toHaveLength(1);
    expect(placeBars(at('district', data))).toMatchObject({ by: 'church', tithe: [{ label: 'Kikoni' }] });
    expect(placeBars(at('church', data))).toBeNull();
    expect(placeBars(undefined)).toBeNull();
  });
});

describe('the target line and comparisons (L235.2, L235.3)', () => {
  it('names the quarter when the window is a month', () => {
    expect(targetKey('month')).toBe('dashboard.target_progress_quarter');
    expect(targetKey('quarter')).toBe('dashboard.target_progress');
    expect(targetKey('year')).toBe('dashboard.target_progress');
  });

  it('compares with no missing or zero earlier figure', () => {
    for (const none of [null, undefined, 0, '0']) expect(hasEarlier(none), String(none)).toBe(false);
    expect(hasEarlier(12)).toBe(true);
    expect(hasEarlier(-1)).toBe(true);
  });
});
