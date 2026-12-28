import type { Page } from '@playwright/test';

import { CONFIG, USER } from './p2-mocks';
import { paperModel } from './p4-mocks';

/**
 * Mocked API for the phase 7 screenshots (route interception, no database): a Youth director's Home, My Reports
 * with the roster, the zone summary, the Union report and announcements (inbox, compose, sent). Shapes follow
 * API_CONTRACT.md "Phase 7".
 */
export const API = 'http://api.test/api/v1';

const DIRECTOR = {
  ...USER, name: 'Dan Director', email: 'dan@example.test', language: 'en', roles: ['departmental_director'],
  permissions: ['reports.view.seen_by', 'reports.export', 'forms.request', 'announcements.send'],
  postings: [], zone_leaderships: [], views: ['department'],
  all_postings: [{ post_type: 'unit', position: 'director', unit: { id: 4, key: 'youth', name: 'Youth Ministries', kind: 'department' } }],
};

const ZONES = [
  { id: 1, code: 'KLA', name: 'Kampala Zone', type: 'zone', districts: [] },
  { id: 9, code: 'KS', name: 'Kampala Station', type: 'station', districts: [] },
];

const DEPT = { key: 'youth', name: 'Youth Ministries' };
const FORMS = [
  { key: 'youth_q', name: 'Youth Ministries Quarterly Report', cycle: 'quarterly', subject_level: 'district', department: DEPT.name, department_key: 'youth', owned: true },
  { key: 'youth_m', name: 'Youth Ministries Monthly Report', cycle: 'monthly', subject_level: 'district', department: DEPT.name, department_key: 'youth', owned: true },
];
/** The paper title, as the API sends it in `title` and `form_title`; the display name travels beside it (L213.1). */
const PAPER_TITLE = 'YOUTH MINISTRIES REPORTING ACTIVITIES';
const titled = (f: (typeof FORMS)[number]) => ({ key: f.key, title: PAPER_TITLE, display_name: f.name });

const PERIODS = [
  { id: 4, label: 'Q4 2026', year: 2026, number: 4, starts_on: '2026-10-01', ends_on: '2026-12-31', due_on: '2027-01-05' },
  { id: 3, label: 'Q3 2026', year: 2026, number: 3, starts_on: '2026-07-01', ends_on: '2026-09-30', due_on: '2026-10-05' },
];

const DISTRICTS = ['Makerere', 'Nsambya', 'Rubaga', 'Kawempe'];
type Status = 'sent' | 'late' | 'not_submitted' | 'not_due';

const entry = (form: (typeof FORMS)[number], status: Status, submissionId: number | null, returned = false) => ({
  form: titled(form), period: { id: form.cycle === 'quarterly' ? 4 : 12, label: form.cycle === 'quarterly' ? 'Q4 2026' : 'December 2026', due_on: '2027-01-05' },
  status, returned, submission_id: submissionId,
});
const counts = (list: { status: Status }[]) => {
  const c = { expected: list.length, sent: 0, late: 0, not_submitted: 0, not_due: 0 };
  for (const e of list) c[e.status] += 1;
  return c;
};
const districtNode = (i: number) => {
  const forms = [
    entry(FORMS[0], (['sent', 'late', 'not_due', 'not_submitted'] as Status[])[i % 4], i % 4 < 2 ? 800 + i : null),
    entry(FORMS[1], (['sent', 'sent', 'not_submitted', 'not_due'] as Status[])[i % 4], i % 4 < 2 ? 900 + i : null, i === 2),
  ];
  return { id: 3 + i, name: DISTRICTS[i], counts: counts(forms), forms };
};
const zoneNode = (z: (typeof ZONES)[number], idx: number[]) => {
  const districts = idx.map(districtNode);
  return { id: z.id, code: z.code, name: z.name, type: z.type, counts: counts(districts.flatMap((d) => d.forms)), forms: [], districts };
};
const ROSTER = {
  window: { kind: 'quarter', from: '2026-10-01', to: '2026-12-31', label: '2026-Q4' },
  forms: FORMS.map((f) => ({ ...titled(f), cycle: f.cycle, department: DEPT })),
  zones: [zoneNode(ZONES[0], [0, 1, 2]), zoneNode(ZONES[1], [3])],
  totals: { expected: 8, sent: 3, late: 1, not_submitted: 2, not_due: 2 },
};

const latest = (i: number) => ({
  id: 800 + i, reference_no: `CUC/YQ/2026/${i}`, form: titled(FORMS[0]),
  period: { id: 4, label: 'Q4 2026', ends_on: '2026-12-31' }, subject: { type: 'district', id: 3 + i, name: DISTRICTS[i % 4] },
  zone: { id: 1, name: 'Kampala Zone', type: 'zone' }, submitted_at: `2026-12-2${i}T09:00:00+03:00`, display_status: i === 1 ? 'late' : 'submitted',
});

const submissionRow = (i: number) => ({
  id: 800 + i, reference_no: `CUC/YQ/2026/${i}`, form: titled(FORMS[0]), form_key: 'youth_q',
  period: { id: 4, label: 'Q4 2026', due_on: '2027-01-05', ends_on: '2026-12-31' }, district: DISTRICTS[i % 4], district_id: 3 + i, zone_id: 1, zone: 'Kampala Zone',
  status: 'submitted', display_status: i === 1 ? 'late' : 'submitted', is_late: i === 1, completeness_pct: 100, submitted_at: `2026-12-2${i}T09:00:00+03:00`,
});

const KPI = { key: 'reports_submitted', label: 'Reports submitted', value: 31, previous: 26, unit: null, spark: [6, 8, 7, 10], range: 'ytd', from: '2026-01-01', to: '2026-12-31', source_cycle: null };
const HOME = {
  role_view: 'department', empty: false,
  context: { period: { id: 4, label: 'Q4 2026' }, zone: null, periods: [{ id: 4, label: 'Q4 2026' }], zones: [], views: ['department'], trend_years: [2026] },
  period_summaries: [], kpis: [KPI],
  submission_status: {
    form_key: 'all', form_title: 'All', period_label: 'Q4 2026', due_on: '2027-01-05', expected: 8, on_time: 3, late: 1, missing: 2, not_due: 2,
    range: 'ytd', from: '2026-01-01', to: '2026-12-31',
    by_zone: [{ zone_id: 1, code: 'KLA', name: 'Kampala Zone', expected: 6, on_time: 2, late: 1, missing: 2 }, { zone_id: 9, code: 'KS', name: 'Kampala Station', expected: 2, on_time: 1, late: 0, missing: 0 }],
    by_form: [{ form_key: 'youth_q', form_title: PAPER_TITLE, display_name: FORMS[0].name, expected: 4, on_time: 1, late: 1, missing: 1 }, { form_key: 'youth_m', form_title: PAPER_TITLE, display_name: FORMS[1].name, expected: 4, on_time: 2, late: 0, missing: 1 }],
  },
  home_stats: [
    { id: 1, form_key: 'youth_q', field_key: 'b.c2', kind: 'kpi', label: 'Youth baptisms', total: 'sum', value: 63, previous: 48, unit: null, period: PERIODS[0], series: [], by: [], sample: false },
    { id: 2, form_key: 'youth_q', field_key: 'a.r.invested', denominator_key: 'a.r.total', kind: 'ratio', label: 'Adventurer investiture rate', total: 'sum', value: 42.9, previous: 38.1, unit: '%', numerator: 30, denominator: 70, period: PERIODS[0], series: [], by: [], sample: false },
  ],
  latest: [0, 1, 2, 3, 0].map((i, n) => ({ ...latest(i), id: 800 + n })),
};

const ANNOUNCE = [
  { id: 9, title: 'Camp meeting programme', body: 'The programme for the August camp meeting is attached. Please share it with your districts.', author: 'Executive Secretary', audience_kind: 'everyone', published_at: '2026-12-22T09:00:00+03:00', edited_at: null, read: false, has_attachment: true, attachment: { name: 'programme.pdf', mime: 'application/pdf', size: 182044 } },
  { id: 8, title: 'Year-end reports', body: 'Quarter four reports are due on 5 January.', author: 'President', audience_kind: 'departmentals', published_at: '2026-12-15T09:00:00+03:00', edited_at: '2026-12-16T09:00:00+03:00', read: true, has_attachment: false, attachment: null },
];
const sent = (id: number, status: 'draft' | 'published' | 'hidden', extra: Record<string, unknown> = {}) => ({
  id, title: ['Youth rally', 'Pathfinder camporee', 'Music festival'][id % 3], body: 'Dates and places are below. Reply to your zone leader.', audience_kind: ['pastors', 'departmentals', 'everyone'][id % 3], status,
  published_at: status === 'draft' ? null : '2026-12-10T09:00:00+03:00', edited_at: id === 2 ? '2026-12-12T09:00:00+03:00' : null, hidden_at: status === 'hidden' ? '2026-12-11T09:00:00+03:00' : null,
  created_at: '2026-12-09T09:00:00+03:00', author: { id: 1, name: 'Dan Director' }, attachment: id === 1 ? { name: 'poster.png', mime: 'image/png', size: 90000 } : null, reads_count: 12,
  can: { edit: true, publish: status === 'draft', hide: status === 'published', unhide: status === 'hidden', delete: true }, ...extra,
});

function compiled(zone: string | null) {
  const scope = zone ? { type: 'zone', id: 1, name: 'Kampala Zone' } : { type: 'conference', id: null, name: 'Central Uganda Conference' };
  const base = paperModel({ rows: 10 });
  const districts = DISTRICTS.map((name, i) => ({
    zone: { id: i === 3 ? 9 : 1, name: i === 3 ? 'Kampala Station' : 'Kampala Zone', type: i === 3 ? 'station' : 'zone' },
    district: { id: 3 + i, name }, status: i < 2 ? 'sent' : i === 2 ? 'not_submitted' : 'not_due', submission_id: i < 2 ? 800 + i : null,
  }));
  const sentCount = 2;
  return {
    paper: {
      ...base,
      submission: { id: null, status: 'compiled', revision: null, latest_revision: null },
      compiled: { sent: sentCount, expected: 4, subject_level: 'district', scope },
      title: 'YOUTH MINISTRIES QUARTERLY REPORT',
      title_block: [{ label: 'QUARTER', value: 'Q4 2026' }, { label: 'DISTRICT', value: '—' }],
      meta: { period: 'Q4 2026', subject: scope.name, subject_level: zone ? 'zone' : 'conference', submitted_by: null, submitted_at: null, received_at: null },
      blocks: [
        { kind: 'note', section: null, block: null, role: 'compiled', text: `Compiled from ${sentCount} of 4 district reports — ${scope.name} — Q4 2026` },
        ...base.blocks.filter((b) => b.kind !== 'sign_off'),
      ],
      footer: { reference_no: null, version: null, verify: null, edited: null, text: 'Central Uganda Conference — reporting system' },
      warnings: [],
    },
    sent: sentCount, expected: 4, subject_level: 'district', scope, districts,
  };
}

export async function mockP7(page: Page, opts: { emptyHome?: boolean } = {}): Promise<void> {
  page.on('pageerror', (e) => console.log('PAGEERROR', e.message));
  page.on('console', (m) => { if (m.type() === 'error' && !/api\.test|Failed to load resource/.test(m.text())) console.log('CONSOLE', m.text().slice(0, 300)); });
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
    if (p === 'me') return json({ user: DIRECTOR });
    if (p === 'config') return json(CONFIG);
    if (p.startsWith('i18n/')) return json({ locale: p.slice(5), version: 'v-test-1', app: {}, term: {} });
    if (p === 'dashboard') return json(opts.emptyHome ? { ...HOME, empty: true, kpis: [], submission_status: undefined, home_stats: [], latest: [] } : HOME);
    if (p === 'forms') return json({ data: FORMS });
    if (/^forms\/[a-z_]+$/.test(p)) return json({ periods: PERIODS });
    if (/^forms\/[a-z_]+\/periods\/\d+\/compiled$/.test(p)) return json(compiled(q.get('zone')));
    if (p === 'submissions/roster') return json(ROSTER);
    if (p === 'submissions') return json({ data: [0, 1, 2, 3, 0].map((i, n) => ({ ...submissionRow(i), id: 800 + n })), meta: { current_page: 1, last_page: 1, total: 5 } });
    if (/^submissions\/\d+\/paper$/.test(p)) return json({ paper: paperModel({ rows: 10 }) });
    if (p === 'directory/org') return json({ zones: ZONES });
    const one = /^announcements\/(\d+)$/.exec(p);
    if (one) {
      const found = ANNOUNCE.find((a) => a.id === Number(one[1]));
      return found ? json({ ...found, state: 'published' }) : json({ message: 'Not found' }, 404);
    }
    if (p === 'announcements') return json({ data: ANNOUNCE, current_page: 1, last_page: 2, total: 27 });
    if (p === 'admin/announcements') return json({ data: [sent(3, 'draft'), sent(1, 'published'), sent(2, 'hidden')], meta: { current_page: 1, last_page: 1, per_page: 25, total: 3 } });
    if (p === 'form-reviews') return json({ data: [] });
    if (req.method() === 'GET') return json({ data: [], unread: 0 });
    return json({});
  });
}
