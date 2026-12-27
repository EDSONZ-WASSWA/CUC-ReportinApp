import { describe, expect, it } from 'vitest';

import { addDaysYmd, currentMonthIn, daysBetweenYmd, daysLeftFrom, formatDay, monthName, todayIn, ymdInZone } from '../src/lib/confDate';

describe('conference dates (L187)', () => {
  it('today is the conference day, not the UTC day', () => {
    // 22:30 UTC on 31 Dec is already 1 Jan in Kampala (UTC+3)
    const at = Date.UTC(2026, 11, 31, 22, 30);
    expect(todayIn('Africa/Kampala', at)).toBe('2027-01-01');
    expect(todayIn('UTC', at)).toBe('2026-12-31');
    expect(currentMonthIn('Africa/Kampala', at)).toEqual({ year: 2027, month: 1 });
    expect(ymdInZone('2026-12-02T21:30:00Z', 'Africa/Kampala')).toBe('2026-12-03');
  });
  it('adds days on the calendar, across month ends, without a time zone shift', () => {
    expect(addDaysYmd('2027-01-05', -7)).toBe('2026-12-29');
    expect(addDaysYmd('2027-01-05', 1)).toBe('2027-01-06');
    expect(addDaysYmd('2026-02-27', 2)).toBe('2026-03-01');
    expect(daysBetweenYmd('2026-12-27', '2027-01-05')).toBe(9);
    expect(daysBetweenYmd('2027-01-05', '2026-12-27')).toBe(-9);
  });
  it('days left count from the conference today', () => {
    const at = Date.UTC(2026, 11, 31, 22, 30);
    expect(daysLeftFrom('2027-01-05', 'Africa/Kampala', at)).toBe(4);
  });
  it('a plain date is never shifted by the zone; month names follow the language', () => {
    expect(formatDay('2027-01-05', 'en', 'Pacific/Kiritimati')).toBe('5 Jan');
    expect(formatDay('2027-01-05', 'en', 'UTC', true)).toBe('5 Jan 2027');
    expect(formatDay('2026-12-02T21:30:00Z', 'en', 'Africa/Kampala')).toBe('3 Dec');
    expect(monthName(2026, 3, 'en', true)).toBe('March');
    expect(monthName(2026, 3, 'lg')).toBe('Mar');
  });
});
