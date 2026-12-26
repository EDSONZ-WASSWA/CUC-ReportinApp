import { describe, expect, it } from 'vitest';

import { reportTone, isSent, URGENT_DAYS } from '../src/lib/reportTone';
import { viewKind } from '../src/lib/viewScope';
import {
  defaultFilter, departmentGroups, filtersFor, inFilter, ordinalKey, quarterEndPending, reminders,
} from '../src/features/forms/myFormsModel';
import type { MyFormItem } from '../src/features/forms/types';
import {
  DEFAULT_KPI_RANGE, defaultRanges, rangeQuery, setRange, trendOptions,
} from '../src/features/dashboards/kpiRange';
import {
  currentMonth, editState, groupByDepartment, monthParam, periodEnd, reportsInMonth, stripFor, switchYear, timeLeft, yearChoices,
} from '../src/features/reports/monthStrip';

const item = (over: Partial<MyFormItem> & { cycle?: string }): MyFormItem => ({
  form: { key: 'f', title: 'F', cycle: over.cycle ?? 'monthly' },
  period: { id: 1, label: 'March 2026', due_on: '2026-04-05' },
  submission_id: null,
  display_status: 'not_started',
  completeness_pct: 0,
  ...over,
});

describe('colour rule (L173)', () => {
  it('sent is green with a tick, whatever the days', () => {
    expect(reportTone({ sent: true, daysLeft: -5 })).toBe('sent');
    expect(reportTone({ sent: true, daysLeft: 30 })).toBe('sent');
  });
  it('not sent with 7 days or fewer left is red', () => {
    expect(URGENT_DAYS).toBe(7);
    expect(reportTone({ sent: false, daysLeft: 7 })).toBe('urgent');
    expect(reportTone({ sent: false, daysLeft: 0 })).toBe('urgent');
  });
  it('overdue is red', () => {
    expect(reportTone({ sent: false, daysLeft: -1 })).toBe('urgent');
  });
  it('not sent with more than 7 days left is orange', () => {
    expect(reportTone({ sent: false, daysLeft: 8 })).toBe('soon');
    expect(reportTone({ sent: false, daysLeft: 60 })).toBe('soon');
  });
  it('a missing figure never reads as calm', () => {
    expect(reportTone({ sent: false, daysLeft: null })).toBe('urgent');
  });
  it('late sends count as sent', () => {
    expect(isSent('late')).toBe(true);
    expect(isSent('submitted')).toBe(true);
    expect(isSent('draft')).toBe(false);
  });
});

describe('My Forms filters (L173)', () => {
  it('always Monthly, Quarterly, Biannual; another cycle only when the user has one', () => {
    expect(filtersFor([])).toEqual(['monthly', 'quarterly', 'biannual']);
    expect(filtersFor([item({ cycle: 'weekly' })])).toEqual(['monthly', 'quarterly', 'biannual', 'weekly']);
  });
  it('monthly forms of a quarter-end month also sit under Quarterly', () => {
    const m = item({ cycle: 'monthly', quarter_end: true });
    expect(inFilter(m, 'monthly')).toBe(true);
    expect(inFilter(m, 'quarterly')).toBe(true);
    expect(inFilter(item({ cycle: 'monthly', quarter_end: false }), 'quarterly')).toBe(false);
    expect(inFilter(item({ cycle: 'quarterly' }), 'quarterly')).toBe(true);
    expect(inFilter(item({ cycle: 'quarterly' }), 'monthly')).toBe(false);
  });
  it('the quarter-end dot shows while a quarter-end report is unsent, and clears once sent', () => {
    expect(quarterEndPending([item({ quarter_end: true })])).toBe(true);
    expect(quarterEndPending([item({ quarter_end: true, display_status: 'submitted' })])).toBe(false);
    expect(quarterEndPending([item({ quarter_end: false })])).toBe(false);
  });
  it('opens on Monthly, or the first filter that holds a form', () => {
    expect(defaultFilter([item({ cycle: 'monthly' })])).toBe('monthly');
    expect(defaultFilter([item({ cycle: 'quarterly' })])).toBe('quarterly');
    expect(defaultFilter([])).toBe('monthly');
  });
});

describe('department cards (L173)', () => {
  const d = (key: string | null, status: MyFormItem['display_status'], days = 10) => item({
    department: key ? { key, name: key.toUpperCase() } : null, display_status: status, days_left: days,
  });
  it('counts forms still to send and puts officer forms last under officers', () => {
    const groups = departmentGroups([d('youth', 'submitted'), d('youth', 'draft'), d(null, 'draft'), d('stewardship', 'not_started'), d('stewardship', 'draft')]);
    expect(groups.map((g) => [g.key, g.toSend])).toEqual([['stewardship', 2], ['youth', 1], ['officers', 1]]);
    expect(groups[2].name).toBeNull();
  });
  it('lists unsent forms first, soonest due first', () => {
    const [g] = departmentGroups([d('a', 'submitted', 1), d('a', 'draft', 9), d('a', 'draft', 2)]);
    expect(g.items.map((i) => [i.display_status, i.days_left])).toEqual([['draft', 2], ['draft', 9], ['submitted', 1]]);
  });
});

describe('Home reminders (L172) and ordinals (L181)', () => {
  it('lists every unsent report, soonest first, and nothing when all are sent', () => {
    const r = reminders([item({ days_left: 9 }), item({ days_left: -2 }), item({ display_status: 'submitted', days_left: 1 })]);
    expect(r.map((i) => i.days_left)).toEqual([-2, 9]);
    expect(reminders([item({ display_status: 'late' })])).toEqual([]);
  });
  it('ordinals come from i18n keys', () => {
    expect(ordinalKey(0)).toBe('forms.ordinal_0');
    expect(ordinalKey(9)).toBe('forms.ordinal_n');
  });
});

describe('KPI range state (L169, L170)', () => {
  it('defaults to year so far on every card', () => {
    expect(DEFAULT_KPI_RANGE).toBe('ytd');
    expect(Object.values(defaultRanges())).toEqual(['ytd', 'ytd', 'ytd', 'ytd']);
  });
  it('each card has its own range', () => {
    const s = setRange(defaultRanges(), 'tithe', 'month');
    expect(s.tithe).toBe('month');
    expect(s.membership).toBe('ytd');
    expect(setRange(s, 'tithe', 'month')).toBe(s);
  });
  it('sends the month only when a card asks for a month', () => {
    expect(rangeQuery(defaultRanges(), '2026-12').month).toBeUndefined();
    expect(rangeQuery(setRange(defaultRanges(), 'baptisms', 'month'), '2026-12')).toMatchObject({ range_baptisms: 'month', month: '2026-12' });
  });
  it('trend range offers 4q, 8q then the years, newest first', () => {
    expect(trendOptions([2024, 2026, 2025])).toEqual(['4q', '8q', 'year:2026', 'year:2025', 'year:2024']);
  });
});

describe('month strip (L176)', () => {
  it('a report sits under the month its period ends', () => {
    expect(periodEnd({ label: 'Q1 2026' })).toEqual({ year: 2026, month: 3 });
    expect(periodEnd({ label: 'Q4 2026' })).toEqual({ year: 2026, month: 12 });
    expect(periodEnd({ label: 'H1 2026' })).toEqual({ year: 2026, month: 6 });
    expect(periodEnd({ label: 'H2 2026' })).toEqual({ year: 2026, month: 12 });
    expect(periodEnd({ label: 'May 2026' })).toEqual({ year: 2026, month: 5 });
    expect(periodEnd({ label: '2026' })).toEqual({ year: 2026, month: 12 });
    expect(periodEnd({ label: 'Q1 2026', ends_on: '2026-03-31' })).toEqual({ year: 2026, month: 3 });
    expect(periodEnd({ label: '???' })).toBeNull();
    expect(periodEnd(null)).toBeNull();
  });
  it('twelve months, empty ones marked', () => {
    const reports = [{ period: { label: 'Q1 2026' } }, { period: { label: 'March 2026' } }, { period: { label: 'May 2026' } }, { period: { label: 'May 2025' } }];
    const strip = stripFor(2026, reports);
    expect(strip).toHaveLength(12);
    expect(strip[2]).toMatchObject({ month: 3, count: 2, empty: false, param: '2026-03' });
    expect(strip[4].count).toBe(1);
    expect(strip[0].empty).toBe(true);
    expect(reportsInMonth(2026, 3, reports)).toHaveLength(2);
    expect(reportsInMonth(2026, 1, reports)).toEqual([]);
  });
  it('the year switch keeps the month and offers the years with reports', () => {
    expect(switchYear({ year: 2026, month: 5 }, 2025)).toEqual({ year: 2025, month: 5 });
    expect(yearChoices(2026, [{ period: { label: 'May 2022' } }])).toEqual([2026, 2025, 2024, 2022]);
  });
  it('defaults to the current month', () => {
    expect(currentMonth(new Date(2026, 11, 27))).toEqual({ year: 2026, month: 12 });
    expect(monthParam(2026, 3)).toBe('2026-03');
  });
  it('groups by department with officers last', () => {
    const g = groupByDepartment([
      { department: null }, { department: { key: 'youth', name: 'Youth' } }, { department: { key: 'ap', name: 'Adventist' } },
    ]);
    expect(g.map((x) => x.key)).toEqual(['ap', 'youth', 'officers']);
  });
  it('edit state: edit while the window is open, then ask, then asked', () => {
    const now = new Date('2026-12-27T10:00:00Z').getTime();
    expect(editState({ edit_window_ends_at: '2026-12-28T10:00:00Z', can: { edit: true } }, now)).toEqual({ kind: 'edit', msLeft: 86_400_000 });
    expect(editState({ edit_window_ends_at: '2026-12-26T10:00:00Z', can: { edit: true, request_edit: true } }, now)).toEqual({ kind: 'ask' });
    expect(editState({ edit_window_ends_at: '2026-12-26T10:00:00Z', can: { request_edit: true }, edit_request: { status: 'pending', requested_at: '2026-12-26' } }, now))
      .toEqual({ kind: 'requested', at: '2026-12-26' });
    expect(editState({ can: {} }, now)).toEqual({ kind: 'read_only' });
    expect(timeLeft(90_000_000)).toEqual({ days: 1, hours: 1, minutes: 0 });
  });
});

describe('view scope (L177)', () => {
  it('a zone leader with a district gets the switch and starts in the district', () => {
    expect(viewKind({ postings: [{ position: 'district_pastor' }], zone_leaderships: [{ type: 'zone' }] })).toMatchObject({ dual: true, station: false, start: 'district' });
  });
  it('a station director has the station view only', () => {
    expect(viewKind({ postings: [], zone_leaderships: [{ type: 'station' }] })).toMatchObject({ dual: false, station: true, start: 'zone' });
  });
  it('a plain pastor has no switch', () => {
    expect(viewKind({ postings: [{ position: 'district_pastor' }] })).toMatchObject({ dual: false, station: false, start: 'district' });
  });
  it('a zone leader with no district is in the zone view without a switch', () => {
    expect(viewKind({ postings: [], zone_leaderships: [{ type: 'zone' }] })).toMatchObject({ dual: false, station: false, start: 'zone' });
  });
});
