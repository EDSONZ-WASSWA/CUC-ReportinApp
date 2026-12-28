import { describe, expect, it } from 'vitest';

import {
  chooseChurch, chooseDistrict, chooseSpan, chooseYear, chooseZone, defaultOfficerFilters, fiscalYearLabel,
  officerWindow, spanChoices, type OfficerFilters,
} from '../src/features/dashboards/officerFilters';

const zones = [{ id: 1, districts: [{ id: 10 }, { id: 11 }] }, { id: 2, districts: [{ id: 20 }] }];
const JAN = { fiscalYearStartMonth: 1 };
const JUL = { fiscalYearStartMonth: 7 };
const full: OfficerFilters = { zoneId: 1, districtId: 10, churchId: 100, year: 2026, span: { kind: 'year' } };

describe('officer filters: the place (L222)', () => {
  it('starts with the whole conference and the current fiscal year', () => {
    expect(defaultOfficerFilters('2026-12-28', JAN)).toEqual({ year: 2026, span: { kind: 'year' } });
    expect(defaultOfficerFilters('2027-03-01', JUL).year).toBe(2026);
  });

  it('a church sets its district and zone', () => {
    const f = chooseChurch(defaultOfficerFilters('2026-12-28', JAN), { id: 200, district_id: 20 }, zones);
    expect(f).toMatchObject({ zoneId: 2, districtId: 20, churchId: 200 });
  });

  it('a district sets its zone and drops the church', () => {
    expect(chooseDistrict(full, 20, zones)).toEqual({ zoneId: 2, districtId: 20, year: 2026, span: { kind: 'year' } });
    expect(chooseDistrict(full, 10, zones)).toBe(full);
  });

  it('clearing a level clears the levels below it, and no more', () => {
    expect(chooseZone(full, undefined)).toEqual({ year: 2026, span: { kind: 'year' } });
    expect(chooseZone(full, 2)).toEqual({ zoneId: 2, year: 2026, span: { kind: 'year' } });
    expect(chooseZone(full, 1)).toBe(full);
    expect(chooseDistrict(full, undefined, zones)).toEqual({ zoneId: 1, year: 2026, span: { kind: 'year' } });
    expect(chooseChurch(full, undefined, zones)).toEqual({ zoneId: 1, districtId: 10, year: 2026, span: { kind: 'year' } });
  });
});

describe('officer filters: the window (L222)', () => {
  it('the running year, quarter or month ends today', () => {
    expect(officerWindow({ year: 2026, span: { kind: 'year' } }, '2026-08-15', JAN)).toEqual({ from: '2026-01-01', to: '2026-08-15' });
    expect(officerWindow({ year: 2026, span: { kind: 'quarter', quarter: 3 } }, '2026-08-15', JAN)).toEqual({ from: '2026-07-01', to: '2026-08-15' });
    expect(officerWindow({ year: 2026, span: { kind: 'month', month: 2 } }, '2026-08-15', JAN)).toEqual({ from: '2026-02-01', to: '2026-02-28' });
  });

  it('follows the fiscal year', () => {
    expect(officerWindow({ year: 2026, span: { kind: 'year' } }, '2028-01-01', JUL)).toEqual({ from: '2026-07-01', to: '2027-06-30' });
    expect(officerWindow({ year: 2026, span: { kind: 'quarter', quarter: 3 } }, '2028-01-01', JUL)).toEqual({ from: '2027-01-01', to: '2027-03-31' });
    expect(officerWindow({ year: 2026, span: { kind: 'month', month: 2 } }, '2028-01-01', JUL)).toEqual({ from: '2027-02-01', to: '2027-02-28' });
  });

  it('offers only quarters and months that have begun', () => {
    const { quarters, months } = spanChoices(2026, '2026-05-02', JAN);
    expect(quarters.map((q) => q.number)).toEqual([1, 2]);
    expect(months.map((m) => m.number)).toEqual([1, 2, 3, 4, 5]);
  });

  it('keeps the quarter or month on a year change only when it has begun there', () => {
    const today = '2026-05-02';
    const q4 = chooseSpan({ year: 2025, span: { kind: 'year' } }, { kind: 'quarter', quarter: 4 });
    expect(chooseYear(q4, 2026, today, JAN).span).toEqual({ kind: 'year' });
    expect(chooseYear(q4, 2024, today, JAN).span).toEqual({ kind: 'quarter', quarter: 4 });
  });

  it('labels a year by its number, or by its span when it does not start in January', () => {
    expect(fiscalYearLabel(2026, JAN)).toBe('2026');
    expect(fiscalYearLabel(2026, JUL)).toBe('Jul 2026 – Jun 2027');
  });
});
