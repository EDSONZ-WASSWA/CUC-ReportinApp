import { describe, expect, it } from 'vitest';

import {
  chooseChurch, chooseDistrict, chooseSpan, chooseYear, chooseZone, defaultOfficerFilters, monthChoices, officerQuery,
  withYear, type OfficerFilters,
} from '../src/features/dashboards/officerFilters';

const zones = [{ id: 1, districts: [{ id: 10 }, { id: 11 }] }, { id: 2, districts: [{ id: 20 }] }];
const JAN = { fiscalYearStartMonth: 1 };
const JUL = { fiscalYearStartMonth: 7 };
const full: OfficerFilters = { zoneId: 1, districtId: 10, churchId: 100, year: 2026, span: { kind: 'year' } };

describe('officer filters: the place (L222)', () => {
  it('starts with the whole conference and the current fiscal year', () => {
    expect(defaultOfficerFilters()).toEqual({ span: { kind: 'year' } });
  });

  it('with a July start, asks for no year first, then works in the answered one (L232.2)', () => {
    const first = defaultOfficerFilters();
    expect(officerQuery(first, JUL)).toBe('range=year');
    expect(withYear(first, undefined)).toBe(first);
    const answered = withYear(first, 2026);
    expect(officerQuery(chooseSpan(answered, { kind: 'month', month: 3 }), JUL)).toBe('range=month&month=2027-03');
    expect(withYear({ ...first, year: 2025 }, 2026).year).toBe(2025);
  });

  it('a church sets its district and zone', () => {
    const f = chooseChurch(defaultOfficerFilters(), { id: 200, district_id: 20 }, zones);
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

describe('officer filters: the window and its query (L222, L230.4)', () => {
  const today = '2026-05-02';
  const base: OfficerFilters = { year: 2026, span: { kind: 'year' } };
  const query = (f: OfficerFilters, fiscal = JAN) => Object.fromEntries(new URLSearchParams(officerQuery(f, fiscal)));

  it('sends one range for the page: year, quarter by period, or month', () => {
    expect(query(base)).toEqual({ range: 'year', year: '2026' });
    expect(query(chooseSpan(base, { kind: 'quarter', periodId: 7 }))).toEqual({ range: 'quarter', period: '7' });
    expect(query(chooseSpan(base, { kind: 'month', month: 2 }))).toEqual({ range: 'month', month: '2026-02' });
  });

  it('a month of a fiscal year that starts in July falls in the next calendar year', () => {
    expect(query(chooseSpan(base, { kind: 'month', month: 2 }), JUL)).toEqual({ range: 'month', month: '2027-02' });
  });

  it('sends the places chosen, and the language', () => {
    expect(query(full)).toEqual({ range: 'year', year: '2026', zone: '1', district: '10', church: '100' });
    expect(query({ ...base, zoneId: 2 })).toEqual({ range: 'year', year: '2026', zone: '2' });
    expect(officerQuery(base, JAN, 'lg')).toContain('locale=lg');
  });

  it('offers only months that have begun', () => {
    expect(monthChoices(2026, today, JAN).map((m) => m.number)).toEqual([1, 2, 3, 4, 5]);
  });

  it('keeps a month on a year change only when it has begun there; a quarter goes with its year', () => {
    const month = chooseSpan({ year: 2025, span: { kind: 'year' } }, { kind: 'month', month: 11 });
    expect(chooseYear(month, 2026, today, JAN).span).toEqual({ kind: 'year' });
    expect(chooseYear(month, 2024, today, JAN).span).toEqual({ kind: 'month', month: 11 });
    const quarter = chooseSpan(base, { kind: 'quarter', periodId: 7 });
    expect(chooseYear(quarter, 2025, today, JAN).span).toEqual({ kind: 'year' });
  });
});
