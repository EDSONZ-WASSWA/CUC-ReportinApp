import { describe, expect, it } from 'vitest';

import vectors from '../../tests/home-stats-vectors.json';
import {
  attachmentProblem, AUDIENCES, audienceKey, composeFrom, composeReady, createFields, editReady, EMPTY_COMPOSE,
  multipartFields, sentActions, updateFields, MAX_ATTACHMENT_BYTES, type SentAnnouncement,
} from '../src/features/announcements/model';
import type { HomeCard, HomeStat } from '../src/features/builder/api';
import {
  homeCells, homeFields, homeStatProblem, newHomeStat, normaliseStats, statFields, statProblem, withKind,
} from '../src/features/builder/homeStats';
import { latestRows, trendFigures } from '../src/features/dashboards/departmentHome';
import { homeCardView } from '../src/features/dashboards/homeCard';
import type { FormDefinition } from '../src/features/forms/types';
import { itemsForView, topReminders, HOME_REMINDERS } from '../src/features/forms/myFormsModel';
import type { MyFormItem } from '../src/features/forms/types';
import { notificationHref, pushHref } from '../src/features/notifications/href';
import {
  compilableForms, compiledFileName, compiledPath, defaultDeptFilters, departmentChoices, entryPill, forForm, mayFill,
  requestHref, requestPreset, rosterPath, sentOf, windowParams, zoneSummaries, type RosterZone,
} from '../src/features/reports/departmentModel';
import { viewKind } from '../src/lib/viewScope';

describe('view kinds (L198, L203.6, L204)', () => {
  const dept = { unit: { kind: 'department' } };
  const pastor = { position: 'district_pastor' };
  it('takes the switch from /me views, not from the postings', () => {
    // A delegated or acting role the postings do not show is offered, in the server's order.
    expect(viewKind({ postings: [pastor], views: ['district', 'department'] })).toMatchObject({ dual: true, start: 'district', views: ['district', 'department'] });
    // A posting the server does not count gives no view.
    expect(viewKind({ postings: [pastor], all_postings: [dept], views: ['district'] })).toMatchObject({ dual: false, views: ['district'] });
    expect(viewKind({ zone_leaderships: [{ type: 'zone' }], all_postings: [dept], views: ['zone', 'department'] }).views).toEqual(['zone', 'department']);
  });
  it('a director with no other posting is in the department view with no switch', () => {
    expect(viewKind({ all_postings: [dept], views: ['department'] })).toMatchObject({ dual: false, start: 'department' });
  });
  it('the conference and delegated views are not switch options', () => {
    expect(viewKind({ views: ['conference'] }).views).toEqual([]);
    expect(viewKind({ views: ['delegated'] }).dual).toBe(false);
  });
  it('has no switch when /me sends no views (an older server), and starts where the postings point', () => {
    expect(viewKind({ postings: [pastor], all_postings: [dept] })).toMatchObject({ dual: false, views: [], start: 'district' });
    expect(viewKind({ all_postings: [dept] }).start).toBe('department');
  });
  it('My Forms in the department view lists what the district view does', () => {
    const items = [{ subject: { type: 'district', id: 1 } }, { subject: { type: 'zone', id: 2 } }] as unknown as MyFormItem[];
    expect(itemsForView(items, { station: false, scope: 'department' })).toHaveLength(1);
  });
});

describe('My Reports filters (L199)', () => {
  const d = defaultDeptFilters({ year: 2026, month: 11 });
  it('default to the own unit, this year and quarter, every status', () => {
    expect(d).toEqual({ department: '', year: 2026, span: 'q4', status: '', form: '' });
    expect(rosterPath(d)).toBe('submissions/roster?unit=mine&quarter=2026-Q4');
  });
  it('send one window only', () => {
    expect(windowParams({ year: 2026, span: '' })).toEqual({ year: '2026' });
    expect(windowParams({ year: 2026, span: 'm3' })).toEqual({ month: '2026-03' });
    expect(windowParams({ year: 2025, span: 'q1' })).toEqual({ quarter: '2025-Q1' });
  });
  it('a chosen department replaces unit=mine; status and zone go along', () => {
    expect(rosterPath({ ...d, department: 'youth', zone: 3, status: 'submitted' })).toBe(
      'submissions/roster?department=youth&quarter=2026-Q4&zone=3&status=sent%2Clate',
    );
    expect(rosterPath({ ...d, status: 'not_submitted' })).toContain('status=not_submitted%2Cnot_due');
  });
  it('offers the departments of the readable forms', () => {
    expect(departmentChoices([
      { department: 'Youth', department_key: 'youth' }, { department: 'Health', department_key: 'health' },
      { department: 'Youth', department_key: 'youth' }, { department: null, department_key: null },
    ])).toEqual([{ value: 'health', label: 'Health' }, { value: 'youth', label: 'Youth' }]);
  });
});

const entry = (key: string, periodId: number, status: 'sent' | 'late' | 'not_submitted' | 'not_due', returned = false) => ({
  form: { key, title: key.toUpperCase() }, period: { id: periodId, label: `P${periodId}`, due_on: '2026-10-05' }, status, returned, submission_id: null,
});
const zone: RosterZone = {
  id: 3, code: 'KLA', name: 'Kampala', type: 'zone',
  counts: { expected: 4, sent: 1, late: 1, not_submitted: 1, not_due: 1 },
  forms: [entry('women', 9, 'sent')],
  districts: [
    { id: 7, name: 'Makerere', counts: { expected: 2, sent: 0, late: 1, not_submitted: 0, not_due: 1 }, forms: [entry('youth', 5, 'late'), entry('youth', 6, 'not_due')] },
    { id: 8, name: 'Nsambya', counts: { expected: 1, sent: 0, late: 0, not_submitted: 1, not_due: 0 }, forms: [entry('health', 5, 'not_submitted', true)] },
  ],
};

describe('roster model (L199)', () => {
  it('names each state, a returned report first', () => {
    expect(entryPill({ status: 'sent', returned: false }).key).toBe('reports.entry_sent');
    expect(entryPill({ status: 'not_due', returned: false }).tone).toBe('draft');
    expect(entryPill({ status: 'not_submitted', returned: true }).key).toBe('reports.entry_returned');
    expect(sentOf(zone.counts)).toBe(2);
  });
  it('narrows to one form, recounting and dropping empty districts', () => {
    const [z] = forForm([zone], 'youth');
    expect(z.districts.map((x) => x.name)).toEqual(['Makerere']);
    expect(z.forms).toEqual([]);
    expect(z.counts).toEqual({ expected: 2, sent: 0, late: 1, not_submitted: 0, not_due: 1 });
    expect(forForm([zone], 'nothing')).toEqual([]);
    expect(forForm([zone], '')).toEqual([zone]);
  });
  it('offers one zone summary per form and period of the chosen zone', () => {
    expect(zoneSummaries([zone], 3).map((s) => `${s.formKey}/${s.periodId}`)).toEqual(['health/5', 'women/9', 'youth/5', 'youth/6']);
    expect(zoneSummaries([zone], 99)).toEqual([]);
    expect(zoneSummaries([zone], undefined)).toEqual([]);
  });
});

describe('compiled reports (L197)', () => {
  it('build the paper, PDF and Excel paths', () => {
    expect(compiledPath({ formKey: 'youth_q', periodId: 5 })).toBe('forms/youth_q/periods/5/compiled');
    expect(compiledPath({ formKey: 'youth_q', periodId: 5, zone: 3, locale: 'en' }, 'xlsx')).toBe('forms/youth_q/periods/5/compiled.xlsx?zone=3&locale=en');
    expect(compiledFileName('youth_q', 'Q3 2026', 'pdf', 'KLA')).toBe('youth_q-Q3 2026-KLA.pdf');
  });
  it('offer the own forms, never church level', () => {
    const forms = [{ owned: true, subject_level: 'district', key: 'a' }, { owned: false, subject_level: 'zone', key: 'b' }, { owned: true, subject_level: 'church', key: 'c' }];
    expect(compilableForms(forms, false).map((f) => f.key)).toEqual(['a']);
    expect(compilableForms(forms, true).map((f) => f.key)).toEqual(['a', 'b']);
  });
});

describe('request preset (L199)', () => {
  it('asks for a change of the chosen form, else a new form', () => {
    expect(requestHref('youth_q')).toBe('/(app)/requests/forms/new?kind=change&form=youth_q');
    expect(requestHref('')).toBe('/(app)/requests/forms/new?kind=new');
  });
  it('reads the URL, leaving anything unknown at new', () => {
    expect(requestPreset({ kind: 'change', form: 'youth_q' })).toEqual({ kind: 'change', formKey: 'youth_q' });
    expect(requestPreset({ kind: 'nonsense', form: 'youth_q' })).toEqual({ kind: 'new', formKey: null });
    expect(requestPreset({})).toEqual({ kind: 'new', formKey: null });
  });
});

describe('department Home (L198)', () => {
  it('draws only the trend figures the server gave', () => {
    const trend = [{ period_id: 1, label: 'Q1', membership: null, baptisms: 4 }, { period_id: 2, label: 'Q2', membership: null, baptisms: 6 }];
    expect(trendFigures(trend)).toEqual(['baptisms']);
    expect(trendFigures([])).toEqual([]);
  });
  it('lists the latest with the subject and app status', () => {
    expect(latestRows([{
      id: 1, reference_no: null, form: { key: 'youth_q', title: 'Youth' }, period: { id: 5, label: 'Q3 2026', ends_on: '2026-09-30' },
      subject: { type: 'district', id: 7, name: 'Makerere' }, zone: null, submitted_at: '2026-10-02T09:00:00+03:00', display_status: 'late',
    }])).toEqual([{ id: 1, title: 'Youth', subject: 'Makerere', period: 'Q3 2026', submittedAt: '2026-10-02T09:00:00+03:00', status: 'late' }]);
    expect(latestRows(undefined)).toEqual([]);
  });
});

describe('the ratio card (L198)', () => {
  const card: HomeCard = {
    id: 1, form_key: 'youth_q', field_key: 'a.r.n', denominator_key: 'a.r.m', kind: 'ratio', label: 'Investiture rate', total: 'sum',
    value: 42.9, previous: 38.1, unit: '%', period: null, series: [], by: [], sample: false, numerator: 30, denominator: 70,
  };
  it('shows the percentage and its change in points', () => {
    expect(homeCardView(card)).toMatchObject({ shape: 'ratio', value: 42.9, points: 4.8, numerator: 30, denominator: 70 });
  });
  it('has no value or change when the denominator was 0', () => {
    expect(homeCardView({ ...card, value: null, previous: null })).toMatchObject({ value: null, points: null });
  });
});

describe('Home statistics rules shared with the API (tests/home-stats-vectors.json)', () => {
  const fields = statFields([vectors.definition as unknown as FormDefinition]);
  it.each(vectors.cases.map((c) => [c.name, c] as const))('%s', (_name, c) => {
    const stats = c.stats.map((s, i) => ({ sort: i + 1, active: true, ...s })) as unknown as HomeStat[];
    expect(statProblem(fields, stats)).toEqual(c.expect);
  });
});

describe('the builder offers the ratio', () => {
  const def = vectors.definition as unknown as FormDefinition;
  const all = [...homeFields(def), ...homeCells(def)];
  it('lists matrix cells apart, numbers only', () => {
    expect(homeCells(def).map((c) => c.value)).toEqual(['m.r1.n', 'm.r1.x', 'm.r2.n', 'm.r2.x']);
    expect(homeFields(def).map((c) => c.value)).not.toContain('gv.gv1');
  });
  it('a cell starts as a ratio that asks for its denominator', () => {
    const s = newHomeStat(def, 'm.r1.n', 1);
    expect(s).toMatchObject({ kind: 'ratio', total: 'sum', label: { en: 'Row 1' } });
    expect(homeStatProblem([s], all)).toEqual({ index: 0, code: 'missing_denominator' });
    expect(homeStatProblem([{ ...s, denominator_key: 'm.r2.n' }], all)).toBeNull();
    expect(homeStatProblem([{ ...s, kind: 'kpi' }], all)).toEqual({ index: 0, code: 'unknown_field' });
    const two = [{ ...s, denominator_key: 'm.r2.n' }, { ...s, denominator_key: 'm.r2.n' }];
    expect(homeStatProblem(two, all)).toEqual({ index: 1, code: 'validation_failed' });
  });
  it('keeps a denominator only on a ratio', () => {
    const s: HomeStat = { field_key: 'a.a1', kind: 'kpi', label: { en: 'A' }, total: 'latest', sort: 1, active: true };
    const ratio = withKind(s, 'ratio');
    expect(ratio).toMatchObject({ total: 'sum', denominator_key: null });
    expect('denominator_key' in withKind({ ...ratio, denominator_key: 'a.a4' }, 'line')).toBe(false);
    expect('denominator_key' in normaliseStats([{ ...s, denominator_key: null }])[0]).toBe(false);
  });
});

describe('announcements (L200)', () => {
  it('has the four audiences; a legacy row is named as earlier', () => {
    expect(AUDIENCES).toEqual(['everyone', 'departmentals', 'pastors', 'officers']);
    expect(audienceKey('pastors')).toBe('announcements.audience_pastors');
    expect(audienceKey('legacy')).toBe('announcements.audience_legacy');
  });
  it('needs a title, a body and a chosen audience; none is preselected', () => {
    expect(EMPTY_COMPOSE.audience).toBeNull();
    expect(composeReady({ title: 'a', body: 'b', audience: null })).toBe(false);
    expect(composeReady({ title: ' ', body: 'b', audience: 'everyone' })).toBe(false);
    expect(createFields({ title: ' a ', body: 'b', audience: 'officers' }, false)).toEqual({ title: 'a', body: 'b', audience_kind: 'officers', publish: false });
  });
  const row = { title: 'T', body: 'B', audience_kind: 'pastors', published_at: '2026-12-01', can: { edit: true, publish: false, hide: true, unhide: false, delete: true } } as unknown as SentAnnouncement;
  it('never sends the audience of a published announcement', () => {
    expect(updateFields(composeFrom(row), row, false)).toEqual({ title: 'T', body: 'B' });
    expect(updateFields(composeFrom(row), { published_at: null }, true)).toEqual({ title: 'T', body: 'B', audience_kind: 'pastors', remove_attachment: true });
    expect(editReady(composeFrom({ ...row, audience_kind: 'legacy' }), { audience_kind: 'legacy', published_at: 'x' })).toBe(true);
    expect(multipartFields({ publish: true, remove_attachment: false, title: 'T' })).toEqual({ publish: '1', remove_attachment: '0', title: 'T' });
  });
  it('takes a PDF, JPEG or PNG of at most 5 MB', () => {
    expect(attachmentProblem({ type: 'application/pdf', size: MAX_ATTACHMENT_BYTES })).toBeNull();
    expect(attachmentProblem({ type: 'image/gif', size: 1 })).toBe('type');
    expect(attachmentProblem({ type: 'image/png', size: MAX_ATTACHMENT_BYTES + 1 })).toBe('size');
  });
  it('the Sent row offers what the server allows, publish first', () => {
    expect(sentActions(row)).toEqual(['edit', 'hide', 'delete']);
    expect(sentActions({ can: { edit: true, publish: true, hide: false, unhide: true, delete: false } })).toEqual(['publish', 'edit', 'unhide']);
  });
  it('a notification opens its announcement', () => {
    expect(notificationHref({ type: 'announcement', data: { announcement_id: 9 } })).toBe('/(app)/announcements?id=9');
  });
});

describe('push taps (L203.4)', () => {
  it('open the announcement or the report, the same way the in-app notification does', () => {
    expect(pushHref({ announcement_id: 9 })).toBe(notificationHref({ type: 'announcement', data: { announcement_id: 9 } }));
    expect(pushHref({ announcement_id: 9 })).toBe('/(app)/announcements?id=9');
    expect(pushHref({ submission_id: 4 })).toBe('/(app)/reports/4');
    expect(pushHref({})).toBeNull();
    expect(pushHref(undefined)).toBeNull();
  });
});

describe('the Draft status choice (L203.3)', () => {
  it('is offered to someone who may fill a report', () => {
    expect(mayFill({ permissions: ['reports.view.district', 'reports.fill.district'], roles: [] })).toBe(true);
    expect(mayFill({ permissions: [], roles: ['delegated_user'] })).toBe(true);
  });
  it('is not offered to a viewer', () => {
    expect(mayFill({ permissions: ['reports.view.all', 'reports.export'], roles: ['president'] })).toBe(false);
    expect(mayFill(null)).toBe(false);
  });
});

describe('Home reminders are capped (L201)', () => {
  const item = (n: number, days: number) => ({ form: { key: `f${n}` }, period: { id: n, due_on: '2026-12-01' }, days_left: days, display_status: 'not_started' }) as unknown as MyFormItem;
  it('shows the five most urgent, overdue first then due soonest, and counts them all', () => {
    const items = [item(1, 9), item(2, -1), item(3, 2), item(4, -40), item(5, 0), item(6, 30), item(7, 5)];
    const r = topReminders(items);
    expect(HOME_REMINDERS).toBe(5);
    expect(r.shown.map((i) => i.days_left)).toEqual([-40, -1, 0, 2, 5]);
    expect(r).toMatchObject({ total: 7, more: true });
    expect(topReminders(items.slice(0, 5)).more).toBe(false);
  });
});
