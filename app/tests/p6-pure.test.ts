import { describe, expect, it } from 'vitest';

import { reportTone, isSent, URGENT_DAYS } from '../src/lib/reportTone';
import { viewKind } from '../src/lib/viewScope';
import {
  attentionOrder, itemKey, defaultFilter, departmentGroups, filtersFor, inFilter, itemsForView, ordinalKey, quarterEndPending, reminders,
} from '../src/features/forms/myFormsModel';
import type { MyFormItem } from '../src/features/forms/types';
import {
  DEFAULT_KPI_RANGE, defaultRanges, setRange, trendOptions,
} from '../src/features/dashboards/kpiRange';
import {
  editState, groupByDepartment, monthParam, periodEnd, stripFromMonths, switchYear, timeLeft, yearChoices,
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
    // the most urgent unsent report decides, even when a monthly one is listed
    expect(defaultFilter([item({ cycle: 'monthly', days_left: 20 }), item({ cycle: 'quarterly', days_left: -2 })])).toBe('quarterly');
    expect(defaultFilter([item({ cycle: 'monthly', days_left: 3 }), item({ cycle: 'quarterly', days_left: 30 })])).toBe('monthly');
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
  it('trend range offers 4q, 8q then the years, newest first', () => {
    expect(trendOptions([2024, 2026, 2025])).toEqual(['4q', '8q', 'year:2026', 'year:2025', 'year:2024']);
  });
});

describe('month strip (L176, L183)', () => {
  it('a report sits under the month its period ends, from ends_on', () => {
    expect(periodEnd({ ends_on: '2026-03-31' })).toEqual({ year: 2026, month: 3 });
    expect(periodEnd({ label: 'Q1 2026' })).toBeNull(); // a label is never parsed
    expect(periodEnd(null)).toBeNull();
  });
  it('twelve months with the server counts, empty ones marked', () => {
    const strip = stripFromMonths(2026, { '3': 2, '5': 1 });
    expect(strip).toHaveLength(12);
    expect(strip[2]).toMatchObject({ month: 3, count: 2, empty: false, param: '2026-03' });
    expect(strip[0].empty).toBe(true);
    expect(stripFromMonths(2026, undefined).every((m) => m.empty)).toBe(true);
  });
  it('the year switch keeps the month; years offered are this year and four before', () => {
    expect(switchYear({ year: 2026, month: 5 }, 2025)).toEqual({ year: 2025, month: 5 });
    expect(yearChoices(2026)).toEqual([2026, 2025, 2024, 2023, 2022]);
    expect(monthParam(2026, 3)).toBe('2026-03');
  });
  it('groups by department with officers last', () => {
    const g = groupByDepartment([
      { department: null }, { department: { key: 'youth', name: 'Youth' } }, { department: { key: 'ap', name: 'Adventist' } },
    ]);
    expect(g.map((x) => x.key)).toEqual(['ap', 'youth', 'officers']);
  });
  it('edit state: can.edit is the truth, time left to the later of window and grant', () => {
    const now = new Date('2026-12-27T10:00:00Z').getTime();
    expect(editState({ edit_window_ends_at: '2026-12-28T10:00:00Z', can: { edit: true } }, now)).toEqual({ kind: 'edit', msLeft: 86_400_000 });
    // a granted edit after the window closed: the grant sets the time left
    expect(editState({
      edit_window_ends_at: '2026-12-26T10:00:00Z', can: { edit: true },
      edit_request: { status: 'granted', requested_at: '2026-12-26T12:00:00Z', grant_ends_at: '2026-12-27T22:00:00Z' },
    }, now)).toEqual({ kind: 'edit', msLeft: 12 * 3_600_000 });
    // the window is later than the grant: the window counts
    expect(editState({
      edit_window_ends_at: '2026-12-29T10:00:00Z', can: { edit: true },
      edit_request: { status: 'granted', requested_at: 'x', grant_ends_at: '2026-12-27T22:00:00Z' },
    }, now)).toEqual({ kind: 'edit', msLeft: 48 * 3_600_000 });
    expect(editState({ edit_window_ends_at: '2026-12-26T10:00:00Z', can: { edit: false, request_edit: true } }, now)).toEqual({ kind: 'ask' });
    expect(editState({ can: { request_edit: true }, edit_request: { status: 'pending', requested_at: '2026-12-26' } }, now))
      .toEqual({ kind: 'requested', at: '2026-12-26' });
    expect(editState({ can: { request_edit: true }, edit_request: { status: 'refused', requested_at: '2026-12-26' } }, now)).toEqual({ kind: 'ask' });
    expect(editState({ can: {} }, now)).toEqual({ kind: 'read_only' });
    expect(timeLeft(90_000_000)).toEqual({ days: 1, hours: 1, minutes: 0 });
  });
});

describe('view scope (L177)', () => {
  it('a zone leader with a district gets the switch and starts in the district', () => {
    expect(viewKind({ postings: [{ position: 'district_pastor' }], zone_leaderships: [{ type: 'zone' }], views: ['district', 'zone'] })).toMatchObject({ dual: true, station: false, start: 'district' });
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

import { churchStatus, churchSummary } from '../src/features/forms/churchStatus';
import { hasProvenance, provenance } from '../src/features/forms/provenance';
import type { FieldDef } from '../src/features/forms/types';

describe('church by church (L174)', () => {
  const cols = [
    { key: 'members', type: 'integer', required: true },
    { key: 'baptisms', type: 'integer', required: true },
    { key: 'notes', type: 'text' },
    { key: 'total', type: 'integer', calc: 'members+baptisms' },
  ] as unknown as FieldDef[];
  it('filled when every required cell holds a value, 0 included', () => {
    expect(churchStatus({ members: 0, baptisms: 0 }, cols)).toBe('filled');
    expect(churchStatus({ members: 40, baptisms: 2, notes: '' }, cols)).toBe('filled');
  });
  it('started when some cell holds a value, not started when none', () => {
    expect(churchStatus({ members: 40 }, cols)).toBe('started');
    expect(churchStatus({ notes: 'x' }, cols)).toBe('not_started'); // only required cells count
    expect(churchStatus({}, cols)).toBe('not_started');
    expect(churchStatus(undefined, cols)).toBe('not_started');
    expect(churchStatus({ members: '', baptisms: null }, cols)).toBe('not_started');
  });
  it('calculated cells never make a row started', () => {
    expect(churchStatus({ total: 5 }, cols)).toBe('not_started');
  });
  it('a required read-only column counts, as in completeness (L193.11)', () => {
    const c = [{ key: 'a', type: 'integer', required: true }, { key: 'b', type: 'integer', required: true, read_only: true }] as unknown as FieldDef[];
    expect(churchStatus({ a: 1 }, c)).toBe('started');
    expect(churchStatus({ a: 1, b: 2 }, c)).toBe('filled');
  });
  it('counts the churches', () => {
    const rows = [{ members: 1, baptisms: 1 }, { members: 1 }, {}];
    expect(churchSummary(rows, cols)).toEqual({ filled: 1, started: 1, total: 3 });
  });
});

describe('church status on the real definitions (L186)', () => {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const fs = require('node:fs') as typeof import('node:fs');
  const load = (key: string) => JSON.parse(fs.readFileSync(`${__dirname}/../../api/database/forms/${key}.json`, 'utf8'));
  const churchTable = (def: { sections: { layout?: string; fields?: FieldDef[]; columns?: FieldDef[] }[] }) => {
    const sec = def.sections.find((x) => x.layout === 'church_table') ?? def.sections[0];
    return (sec.columns ?? sec.fields ?? []) as FieldDef[];
  };
  for (const key of ['secretary_stats_q', 'church_tithe_q']) {
    it(`${key}: nothing typed is not started, every required cell is filled`, () => {
      const cols = churchTable(load(key));
      const cells = cols.filter((c) => !c.calc);
      const required = cells.filter((c) => c.required);
      expect(churchStatus({}, cols)).toBe('not_started');
      const all = Object.fromEntries((required.length ? required : cells).map((c) => [c.key, 1]));
      expect(churchStatus(all, cols)).toBe('filled');
      if (required.length > 1) {
        expect(churchStatus({ [required[0].key]: 0 }, cols)).toBe('started');
      }
    });
  }
});

describe('My Forms follows the view (L185)', () => {
  const mk = (type: string) => ({ ...item({ cycle: 'monthly' }), subject: { type } }) as MyFormItem;
  const all = [mk('church'), mk('district'), mk('zone')];
  it('district view: district and church reports', () => {
    expect(itemsForView(all, { station: false, scope: 'district' }).map((i) => i.subject?.type)).toEqual(['church', 'district']);
  });
  it('zone view: zone reports only', () => {
    expect(itemsForView(all, { station: false, scope: 'zone' }).map((i) => i.subject?.type)).toEqual(['zone']);
  });
  it('station: nothing', () => {
    expect(itemsForView(all, { station: true, scope: 'zone' })).toEqual([]);
  });
  it('a department card takes the tone of its most urgent unsent item', () => {
    const g = departmentGroups([item({ cycle: 'monthly', days_left: 20 }), item({ cycle: 'monthly', days_left: 2 })]);
    expect(g[0].tone).toBe('urgent');
  });
});

describe('one form with several periods (L194.8)', () => {
  const p = (id: number, days: number, extra: Partial<MyFormItem> = {}) =>
    item({ days_left: days, period: { id, label: `P${id}`, due_on: `2026-12-${String(20 + days + 10).padStart(2, '0')}` }, ...extra });
  it('the one due now first, then overdue periods oldest first, then the rest', () => {
    const order = attentionOrder([p(1, -40), p(2, 12), p(3, 5), p(4, -10), p(5, 0, { display_status: 'submitted' })]);
    expect(order.map((i) => i.period.id)).toEqual([3, 1, 4, 2]);
  });
  it('keys are form and period, so the same form twice does not collide', () => {
    expect(itemKey(p(1, 3))).not.toBe(itemKey(p(2, 3)));
    expect(new Set([p(1, 3), p(2, -5), p(3, -50)].map(itemKey)).size).toBe(3);
  });
  it('a department card lists them in that order and keeps sent ones last', () => {
    const g = departmentGroups([p(1, -40), p(2, 12), p(3, 5), p(5, 0, { display_status: 'submitted' })]);
    expect(g[0].items.map((i) => i.period.id)).toEqual([3, 1, 2, 5]);
    expect(g[0].tone).toBe('urgent');
  });
});

describe('filled by, sent by (D24)', () => {
  it('names who filled, who sent and when, and who edited', () => {
    const p = provenance({
      contributors: [{ id: 1, name: 'Pr. A' }, { id: 2, name: 'Pr. B' }, { id: 1, name: 'Pr. A' }],
      sent: { by: { id: 2, name: 'Pr. B' }, at: '2026-12-02T10:00:00Z' },
      first_sent: { by: { id: 1, name: 'Pr. A' }, at: '2026-12-01T09:00:00Z' },
      edited: { count: 1, at: '2026-12-02T10:00:00Z', by: { id: 2, name: 'Pr. B' } },
    });
    expect(p).toEqual({
      filledBy: ['Pr. A', 'Pr. B'], sentBy: 'Pr. B', sentAt: '2026-12-02T10:00:00Z', firstBy: 'Pr. A', firstAt: '2026-12-01T09:00:00Z',
      editedBy: 'Pr. B', editedAt: '2026-12-02T10:00:00Z',
    });
    expect(hasProvenance(p)).toBe(true);
  });
  it('first sent by is left out when the sender and date are the same', () => {
    const at = '2026-12-01T09:00:00Z';
    const who = { id: 1, name: 'Pr. A' };
    expect(provenance({ sent: { by: who, at }, first_sent: { by: who, at } })).toMatchObject({ sentBy: 'Pr. A', firstBy: null, firstAt: null });
  });
  it('a draft with no send shows only who filled; nothing at all hides the line', () => {
    expect(provenance({ contributors: [{ name: 'X' }] })).toMatchObject({ filledBy: ['X'], sentBy: null });
    expect(hasProvenance(provenance({}))).toBe(false);
  });
});
