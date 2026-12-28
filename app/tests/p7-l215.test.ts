import { describe, expect, it } from 'vitest';

import {
  baselineOf, buildValuesPayload, controlFor, dateText, dateValue, type SettingGroup,
} from '../src/features/settings/model';

const group = (value: string | null): SettingGroup => ({
  key: 'calendar',
  items: [{ key: 'reporting.starts_on', type: 'date', value, default: null, applies: 'now' }],
});
const sent = (value: string | null, typed: string) => buildValuesPayload(group(value), { 'reporting.starts_on': dateValue(typed) });

describe('L215.2: the reporting start date setting', () => {
  it('has its own control and is editable', () => {
    expect(controlFor({ type: 'date' })).toBe('date');
  });

  it('round-trips a date and an empty value', () => {
    for (const value of ['2027-01-01', null]) {
      expect(dateValue(dateText(baselineOf(group(value).items[0]!)))).toBe(value);
      expect(sent(value, dateText(value))).toEqual({});
    }
    expect(sent(null, '2027-01-01')).toEqual({ 'reporting.starts_on': '2027-01-01' });
  });

  it('clearing sends null', () => {
    expect(sent('2027-01-01', '')).toEqual({ 'reporting.starts_on': null });
  });
});
