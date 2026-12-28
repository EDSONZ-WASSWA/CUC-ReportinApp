import type { Page } from '@playwright/test';

import { CONFIG, USER } from './p2-mocks';
import { paperModel } from './p4-mocks';
import { PASTOR_PERMS, role } from './p3-mocks';

/**
 * Mocked API for the phase 6 screenshots (route interception, no database): a pastor's Home, My Forms, a fill screen
 * with the church switch, Preview & submit, the Reports list with edit windows, the sign-off list, a zone leader and a
 * station director. Shapes follow design section 3 (docs/p6/DESIGN.md) until API_CONTRACT "Phase 6" is the reference.
 */
export const API = 'http://api.test/api/v1';

export type P6Who = 'pastor' | 'zone' | 'station';

const DISTRICT = { id: 3, name: 'Makerere District' };
const ZONE = { id: 1, name: 'Central Zone' };

function userFor(who: P6Who) {
  const base = { ...USER, conference: USER.conference, language: 'en' };
  if (who === 'pastor') {
    const r = role('pastor');
    return { ...base, name: r.name, email: 'paul@example.test', roles: r.roles, permissions: r.permissions, postings: [{ position: 'district_pastor', district: DISTRICT, zone: ZONE }], zone_leaderships: [], views: ['district'] };
  }
  if (who === 'zone') {
    return {
      ...base, name: 'Zed Zone', email: 'zed@example.test', roles: ['district_pastor', 'zone_leader'],
      permissions: [...PASTOR_PERMS, 'reports.fill.zone', 'reports.view.zone'],
      postings: [{ position: 'district_pastor', district: DISTRICT, zone: ZONE }],
      zone_leaderships: [{ zone: { id: 1, code: 'CZ', name: 'Central Zone' }, type: 'zone' }],
      views: ['district', 'zone'],
    };
  }
  return {
    ...base, name: 'Sara Station', email: 'sara@example.test', roles: ['zone_leader'],
    permissions: ['reports.view.zone', 'reports.export'],
    postings: [], zone_leaderships: [{ zone: { id: 9, code: 'KS', name: 'Kampala Station' }, type: 'station' }], views: ['zone'],
  };
}

const spark = (a: number[]) => a;

const WINDOWS: Record<string, { from: string; to: string }> = {
  month: { from: '2026-12-01', to: '2026-12-31' }, quarter: { from: '2026-10-01', to: '2026-12-31' }, ytd: { from: '2026-01-01', to: '2026-12-31' },
};

/** One KPI card per `range_<kpi>` (the contract takes them in one request); `range` is the status donut's. */
function kpis(rangeOf: (key: string) => string) {
  const make = (key: string, label: string, v: number, prev: number, unit: string | null, sp: number[], cycle: string) => {
    const r = rangeOf(key);
    const f = r === 'month' ? 0.2 : r === 'quarter' ? 0.45 : 1;
    return { key, label, value: Math.round(v * (key === 'membership' ? 1 : f)) || 4, previous: Math.round(prev * (key === 'membership' ? 1 : f)) || 3, unit, spark: spark(sp), range: r, ...WINDOWS[r], as_of: '2026-12-01', source_cycle: cycle };
  };
  return [
    make('membership', 'Membership', 1842, 1790, null, [1700, 1735, 1790, 1842], 'quarterly'),
    make('baptisms', 'Baptisms', 96, 80, null, [12, 18, 25, 41], 'quarterly'),
    make('tithe', 'Tithe received', 148_000_000, 131_000_000, 'UGX', [30, 41, 38, 52], 'monthly'),
    make('reports_submitted', 'Reports submitted', 31, 26, null, [6, 8, 7, 10], 'monthly'),
  ];
}

const TREND4 = [
  { period_id: 1, label: 'Q1 2026', membership: 1700, baptisms: 12 },
  { period_id: 2, label: 'Q2 2026', membership: 1735, baptisms: 18 },
  { period_id: 3, label: 'Q3 2026', membership: 1790, baptisms: 25 },
  { period_id: 4, label: 'Q4 2026', membership: 1842, baptisms: 41 },
];
const TREND8 = [
  { period_id: -3, label: 'Q1 2025', membership: 1510, baptisms: 9 }, { period_id: -2, label: 'Q2 2025', membership: 1560, baptisms: 14 },
  { period_id: -1, label: 'Q3 2025', membership: 1622, baptisms: 11 }, { period_id: 0, label: 'Q4 2025', membership: 1668, baptisms: 22 }, ...TREND4,
];

const STATUS = {
  form_key: 'district_monthly', form_title: 'All reports', period_label: 'December 2026', due_on: '2027-01-05',
  expected: 14, on_time: 8, late: 2, missing: 1, not_due: 3,
  by_zone: [],
  by_department: [
    { key: 'youth', name: 'Youth', on_time: 2, late: 0, missing: 0, not_due: 1 },
    { key: 'stewardship', name: 'Stewardship', on_time: 1, late: 1, missing: 1, not_due: 1 },
    { key: 'womens', name: "Women's Ministries", on_time: 2, late: 0, missing: 0, not_due: 1 },
    { key: 'health', name: 'Health', on_time: 3, late: 1, missing: 0, not_due: 0 },
  ],
  spark: [6, 8, 7, 10],
};

const CHURCHES = [
  { church_id: 1, name: 'Kasubi', received: 12_400_000, remitted: 12_400_000 }, { church_id: 2, name: 'Nakulabye', received: 9_800_000, remitted: 8_100_000 },
  { church_id: 3, name: 'Wandegeya', received: 15_200_000, remitted: 15_200_000 }, { church_id: 4, name: 'Mulago', received: 7_300_000, remitted: 5_000_000 },
  { church_id: 5, name: 'Bwaise', received: 6_100_000, remitted: 6_100_000 },
];

const EXTRA = {
  membership_growth: {
    opening: 1790, closing: 1842, net: 52,
    gains: { baptism: 41, profession_of_faith: 7, letters_in: 18, adjustments: 0, total: 66 },
    losses: { letters_out: 9, deaths: 3, apostasy: 1, missing: 1, adjustments: 0, total: 14 },
  },
  tithe_per_member: {
    level: 'church', average: 61_400,
    by: [{ id: 1, name: 'Kasubi', per_member: 71_000 }, { id: 2, name: 'Nakulabye', per_member: 48_000 }, { id: 3, name: 'Wandegeya', per_member: 82_000 }, { id: 4, name: 'Mulago', per_member: 39_000 }, { id: 5, name: 'Bwaise', per_member: 66_000 }],
  },
  tithe_ratios: { received: 50_800_000, remitted: 46_800_000, remitted_pct: 92.1, target: 60_000_000, target_received: 50_800_000, target_pct: 84.7 },
};

function dashboard(who: P6Who, rangeOf: (key: string) => string, range: string, trend: string) {
  const context = {
    period: { id: 4, label: 'Q4 2026' },
    zone: who === 'station' ? { id: 9, code: 'KS', name: 'Kampala Station', type: 'station' } : { id: 1, code: 'CZ', name: 'Central Zone', type: 'zone' },
    periods: [{ id: 4, label: 'Q4 2026' }, { id: 3, label: 'Q3 2026' }], zones: [], trend_years: [2026, 2025],
  };
  const base = {
    context, period_summaries: [], kpis: kpis(rangeOf),
    trend: trend === '8q' ? TREND8 : trend.startsWith('year:') ? TREND4 : TREND4,
    submission_status: { ...STATUS, range, ...WINDOWS[range] },
  };
  if (who === 'pastor') {
    return { role_view: 'district', ...base, tithe_by_church: CHURCHES, membership_by_church: CHURCHES.map((c, i) => ({ church_id: c.church_id, name: c.name, membership: [380, 410, 520, 280, 252][i] })), extra: EXTRA };
  }
  const districts = [
    { district_id: 3, name: 'Makerere', received: 50_800_000, remitted: 46_800_000 }, { district_id: 4, name: 'Nsambya', received: 41_200_000, remitted: 41_200_000 },
    { district_id: 5, name: 'Rubaga', received: 36_900_000, remitted: 30_400_000 }, { district_id: 6, name: 'Kawempe', received: 28_100_000, remitted: 28_100_000 },
  ];
  const fs = (a: string, b: string, c: string) => [
    { key: 'district_monthly', title: 'District monthly', status: a }, { key: 'stewardship_q', title: 'Stewardship quarterly', status: b }, { key: 'youth_q', title: 'Youth quarterly', status: c },
  ];
  return {
    role_view: 'zone', ...base,
    districts: districts.map((d, i) => ({ id: d.district_id, name: d.name, submitted: 3 - (i % 2), expected: 3, overdue: i === 2 ? 1 : 0 })),
    tithe_by_zone: [], membership_by_zone: [],
    tithe_by_district: districts,
    membership_by_district: districts.map((d, i) => ({ district_id: d.district_id, name: d.name, membership: [1842, 1530, 1210, 980][i] })),
    district_status: [
      { district: { id: 3, name: 'Makerere' }, forms: fs('on_time', 'late', 'missing') },
      { district: { id: 4, name: 'Nsambya' }, forms: fs('on_time', 'on_time', 'on_time') },
      { district: { id: 5, name: 'Rubaga' }, forms: fs('missing', 'not_due', 'missing') },
      { district: { id: 6, name: 'Kawempe' }, forms: fs('on_time', 'late', 'not_due') },
    ],
  };
}

const item = (key: string, title: string, cycle: string, dept: { key: string; name: string } | null, status: string, days: number, extra: Record<string, unknown> = {}) => ({
  form: { key, title, cycle, goes_to: dept ? dept.name : 'President' },
  period: { id: 4, label: cycle === 'quarterly' ? 'Q4 2026' : cycle === 'biannual' ? 'H2 2026' : 'December 2026', due_on: days >= 0 ? '2027-01-05' : '2026-12-20' },
  submission_id: status === 'not_started' ? null : 900 + key.length, display_status: status, completeness_pct: status === 'draft' ? 55 : status === 'submitted' ? 100 : 0,
  submitted_at: status === 'submitted' ? '2026-12-20T09:00:00Z' : null, department: dept, days_left: days, send_open: true, send_opens_on: null, quarter_end: false, subject: { type: 'district', id: 3, name: 'Makerere' }, ...extra,
});

const MY_FORMS = [
  item('district_monthly', "Monthly District Leader's Report", 'monthly', null, 'draft', 9, { quarter_end: true }),
  item('church_monthly', 'Church monthly report', 'monthly', null, 'not_started', 5, { quarter_end: true }),
  item('youth_monthly', 'Youth Ministries monthly', 'monthly', { key: 'youth', name: 'Youth Ministries' }, 'draft', 3),
  item('sabbath_school_q', 'Sabbath School report', 'quarterly', { key: 'sabbath', name: 'Sabbath School' }, 'not_started', -2),
  item('stewardship_q', 'Stewardship quarterly report', 'quarterly', { key: 'stewardship', name: 'Stewardship' }, 'not_started', 12, { send_open: false, send_opens_on: '2026-12-31' }),
  item('womens_ministries_q', "Women's Ministries quarterly", 'quarterly', { key: 'womens', name: "Women's Ministries" }, 'submitted', 12),
  item('youth_q', 'Youth Ministries quarterly', 'quarterly', { key: 'youth', name: 'Youth Ministries' }, 'draft', 30),
  item('zone_quarterly', 'Zone quarterly summary', 'quarterly', null, 'not_started', 8, { subject: { type: 'zone', id: 1, name: 'Central Zone' } }),
  item('health_h', 'Health Ministries half-year', 'biannual', { key: 'health', name: 'Health Ministries' }, 'not_started', 40),
];

const inHours = (h: number) => new Date(Date.now() + h * 3_600_000).toISOString();

function submissionRow(id: number, title: string, cycle: string, label: string, dept: { key: string; name: string } | null, extra: Record<string, unknown> = {}) {
  return {
    id, reference_no: `CUC/${id}/2026`, form: { key: `f${id}`, title }, form_key: `f${id}`, period: { id: id, label, due_on: '2026-12-05', starts_on: label.startsWith('Q3') ? '2026-07-01' : label.startsWith('Q4') ? '2026-10-01' : '2026-12-01', ends_on: label.startsWith('Q3') ? '2026-09-30' : '2026-12-31' },
    district: 'Makerere District', district_id: 3, zone_id: 1, zone: 'Central Zone', department: dept ? { id: id, ...dept } : null,
    status: 'submitted', display_status: 'submitted', is_late: false, completeness_pct: 100, submitted_at: '2026-12-02T10:00:00Z', received_at: null, answers_version: 3,
    sent: { by: { id: 2, name: 'Paul Pastor' }, at: '2026-12-02T10:00:00Z' }, first_sent: { by: { id: 2, name: 'Paul Pastor' }, at: '2026-12-02T10:00:00Z' }, filled_by: [{ id: 2, name: 'Paul Pastor' }, { id: 5, name: 'Amy Associate' }],
    edit_window_ends_at: null, can: {}, edit_request: null, ...extra,
  };
}

const NOV_AND_DEC = () => [
  submissionRow(31, "Monthly District Leader's Report", 'monthly', 'December 2026', null, { edit_window_ends_at: inHours(29), can: { edit: true } }),
  submissionRow(32, 'Church monthly report', 'monthly', 'December 2026', null, { edit_window_ends_at: inHours(-20), can: { request_edit: true } }),
  submissionRow(33, 'Youth Ministries quarterly', 'quarterly', 'Q4 2026', { key: 'youth', name: 'Youth Ministries' }, { edit_window_ends_at: inHours(-90), can: { request_edit: true }, edit_request: { status: 'pending', requested_at: '2026-12-22T08:30:00Z' }, display_status: 'late', is_late: true }),
  submissionRow(34, "Women's Ministries quarterly", 'quarterly', 'Q4 2026', { key: 'womens', name: "Women's Ministries" }, { edit_window_ends_at: inHours(-300), can: { request_edit: true } }),
  submissionRow(35, 'Stewardship quarterly report', 'quarterly', 'Q4 2026', { key: 'stewardship', name: 'Stewardship' }, { edit_window_ends_at: inHours(5), can: { edit: true }, status: 'returned', display_status: 'returned' }),
  submissionRow(36, 'Health Ministries monthly', 'monthly', 'December 2026', { key: 'health', name: 'Health Ministries' }, { edit_window_ends_at: inHours(-60), can: { edit: true }, edit_request: { status: 'granted', requested_at: '2026-12-23T08:30:00Z', grant_ends_at: inHours(40) }, sent: { by: { id: 5, name: 'Amy Associate' }, at: '2026-12-10T08:00:00Z' } }),
];

const FILL_DEF = {
  key: 'church_monthly', schema_version: 2, entry_mode: 'both', title: { en: 'Church monthly report' }, cycle: 'monthly',
  sections: [{
    key: 'churches', title: 'Church figures', layout: 'church_table',
    columns: [
      { key: 'members', label: 'Members', type: 'integer', required: true },
      { key: 'baptisms', label: 'Baptisms', type: 'integer', required: true },
      { key: 'tithe', label: 'Tithe received', type: 'currency', required: true },
      { key: 'visits', label: 'Visits made', type: 'integer' },
    ],
  }],
};

const FILL_ANSWERS = {
  churches: {
    church_1: { _church_name: 'Kasubi', members: 380, baptisms: 4, tithe: 12400000, visits: 22 },
    church_2: { _church_name: 'Nakulabye', members: 410, baptisms: 2 },
    church_3: { _church_name: 'Wandegeya', members: 520, baptisms: 6, tithe: 15200000 },
    church_4: { _church_name: 'Mulago' },
    church_5: { _church_name: 'Bwaise', members: 252, baptisms: 0, tithe: 6100000, visits: 5 },
  },
};

export const fillSubmission = {
  id: 901, reference_no: null, form: { key: 'church_monthly', title: 'Church monthly report' }, form_key: 'church_monthly',
  period: { id: 4, label: 'December 2026', due_on: '2027-01-05' }, district: 'Makerere District', district_id: 3, zone_id: 1, zone: 'Central Zone', department: null,
  status: 'draft', display_status: 'draft', is_late: false, completeness_pct: 55, submitted_at: null, received_at: null, answers_version: 5, form_version: 1,
  answers: FILL_ANSWERS, definition: FILL_DEF, can: { edit: true }, recipients: [{ label: 'President', tag: 'to' }, { label: 'Executive Secretary', tag: 'to' }],
  contributors: [{ id: 2, name: 'Paul Pastor' }, { id: 5, name: 'Amy Associate' }], sent: null,
};

const PENDING = [
  { ...submissionRow(61, 'Church treasurer monthly report', 'monthly', 'November 2026', null, { sent: { by: { id: 40, name: 'Tina Treasurer' }, at: '2026-12-03T09:20:00Z' }, can: { sign_off: true, return: true }, sign_off: { treasurer: { by: 'Tina Treasurer', at: '2026-12-03T09:20:00Z' }, pastor: null } }), church: 'Kasubi Church' },
  { ...submissionRow(62, 'Church treasurer monthly report', 'monthly', 'November 2026', null, { sent: { by: { id: 41, name: 'Tom Treasurer' }, at: '2026-12-04T15:05:00Z' }, can: { sign_off: true, return: true }, sign_off: { treasurer: { by: 'Tom Treasurer', at: '2026-12-04T15:05:00Z' }, pastor: null } }), church: 'Wandegeya Church' },
  { ...submissionRow(63, 'Church treasurer monthly report', 'monthly', 'November 2026', null, { sent: { by: { id: 42, name: 'Ruth Treasurer' }, at: '2026-12-05T11:40:00Z' }, can: { sign_off: true, return: true }, sign_off: { treasurer: { by: 'Ruth Treasurer', at: '2026-12-05T11:40:00Z' }, pastor: null } }), church: 'Nakulabye Church' },
];

export async function mockP6(page: Page, who: P6Who, opts: { pendingSignOffs?: boolean } = {}): Promise<void> {
  const pending = opts.pendingSignOffs ?? who === 'pastor';
  page.on('pageerror', (e) => console.log('PAGEERROR', who, e.message));
  page.on('console', (m) => { if (m.type() === 'error' && !/api\.test|Failed to load resource/.test(m.text())) console.log('CONSOLE', who, m.text().slice(0, 300)); });
  await page.context().addInitScript((api) => {
    window.localStorage.setItem('api_base', api);
    window.localStorage.setItem('auth.token', 'test-token');
    window.localStorage.setItem('cuc_pref_theme', 'system');
  }, API);
  await page.route(`${API}/**`, async (route) => {
    const req = route.request();
    const cors = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
    if (req.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: cors });
    const url = new URL(req.url());
    const p = url.pathname.replace('/api/v1/', '');
    const q = url.searchParams;
    const json = (body: unknown, status = 200) => route.fulfill({ status, headers: cors, contentType: 'application/json', body: JSON.stringify(body) });
    if (p === 'me') return json({ user: userFor(who) });
    if (p === 'config') return json(CONFIG);
    if (p.startsWith('i18n/')) return json({ locale: p.slice(5), version: 'v-test-1', app: {}, term: {} });
    if (p === 'dashboard') {
      const scope = q.get('scope');
      const view: P6Who = who === 'zone' && scope !== 'zone' ? 'pastor' : who;
      const donut = q.get('range') ?? 'ytd';
      const body = dashboard(view, (k) => q.get(`range_${k}`) ?? donut, donut, q.get('trend_range') ?? '4q');
      // L203.6: the switch comes from `context.views`.
      const views = who === 'zone' ? ['district', 'zone'] : who === 'station' ? ['zone'] : ['district'];
      return json({ ...body, context: { ...body.context, views } });
    }
    if (p === 'my/forms') return json({ data: who === 'station' ? [] : MY_FORMS, meta: { reminder_days_before: [7, 3], reminder_days_after: [5] } });
    if (p === 'sign-offs/pending') return json({ data: pending ? PENDING : [] });
    if (p === 'churches') return json({ data: CHURCHES.map((c) => ({ id: c.church_id, name: c.name })) });
    if (p === 'backups') return json({ data: [{ id: 1, created_at: new Date().toISOString() }] });
    if (p === 'submissions' && req.method() === 'GET') {
      const month = q.get('month');
      const q3 = NOV_AND_DEC().slice(1, 3).map((r) => ({ ...r, id: r.id + 100, period: { ...r.period, label: 'Q3 2026', starts_on: '2026-07-01', ends_on: '2026-09-30' } }));
      const all = [...NOV_AND_DEC(), ...q3];
      const meta = (extra: Record<string, unknown> = {}) => ({ current_page: 1, last_page: 1, total: 0, ...extra });
      if (month) return json({ data: all.filter((r) => (r.period.ends_on ?? '').startsWith(month)), meta: meta() });
      const months: Record<string, number> = {};
      for (const r of all) { const m = String(Number((r.period.ends_on ?? '').slice(5, 7))); months[m] = (months[m] ?? 0) + 1; }
      return json({ data: all, meta: meta(q.get('year') ? { months } : {}) });
    }
    if (/^submissions\/\d+\/edits$/.test(p) && req.method() === 'POST') {
      const body = req.postDataJSON() as { dry_run?: boolean };
      if (body.dry_run) {
        return json({
          missing: [], errors: [],
          warnings: [{ id: 'members_drop', severity: 'warning', code: 'check', path: 'churches', row: 'church_2', message: 'Members fell. Check the figure.' }, { id: 'members_drop', severity: 'warning', code: 'check', path: 'churches', row: 'church_3', message: 'Members fell. Check the figure.' }],
          changes: [
            { path: 'churches.church_2.members', old: 410, new: 380 },
            { path: 'churches.church_4.baptisms', old: null, new: 3 },
            { path: 'churches._totals.members', old: 1562, new: 1532, derived: true },
          ],
        });
      }
      return json({ submission: fillSubmission });
    }
    const sub = /^submissions\/(\d+)(?:\/(\w+))?$/.exec(p);
    if (sub) {
      const id = Number(sub[1]);
      const part = sub[2];
      const base = id === 901 ? fillSubmission : id === 902 ? { ...fillSubmission, id: 902, status: 'submitted', display_status: 'submitted', can: { edit: true }, sent: { by: { id: 2, name: 'Paul Pastor' }, at: '2026-12-02T10:00:00Z' }, first_sent: { by: { id: 5, name: 'Amy Associate' }, at: '2026-12-01T08:00:00Z' } } : { ...(PENDING.find((x) => x.id === id) ?? NOV_AND_DEC().find((x) => x.id === id) ?? NOV_AND_DEC()[0]), definition: { ...FILL_DEF, entry_mode: 'district' }, answers: FILL_ANSWERS };
      if (part === 'paper') return json({ paper: { ...paperModel({ rows: 12 }), submission: { id, status: 'submitted', revision: 1, latest_revision: 1 } } });
      if (part === 'preview') return json({ answers: FILL_ANSWERS, completeness: { pct: 100, missing: [] }, violations: [] });
      if (part === 'revisions') return json({ data: [] });
      if (part === 'suggestions') return json({ cells: [] });
      if (req.method() === 'PUT') return json({ submission: fillSubmission });
      return json({ submission: base });
    }
    if (req.method() === 'GET') return json({ data: [], unread: 0 });
    return json({});
  });
}
