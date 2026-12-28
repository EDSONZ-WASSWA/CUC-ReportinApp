import type { Page } from '@playwright/test';

import { CONFIG, USER } from './p2-mocks';
import { paperModel } from './p4-mocks';

/**
 * Mocked API for the phase 8 screenshots (route interception, no database): the President's and the Executive
 * Treasurer's Home, My Reports, Churches and Staff. Shapes follow API_CONTRACT.md "Phase 8". All names and
 * figures are made up.
 */
export const API = 'http://api.test/api/v1';

export type P8Who = 'president' | 'treasurer';

const PERMISSIONS = ['reports.view.all', 'reports.export', 'reports.return', 'reports.mark_received', 'reports.waive', 'giving.view', 'staff.view', 'structure.rename', 'forms.request', 'announcements.send', 'reminders.send', 'targets.manage', 'interventions.decide'];
const officer = (who: P8Who) => {
  const role = who === 'president' ? 'president' : 'executive_treasurer';
  return {
    ...USER, name: who === 'president' ? 'Pr. Paul President' : 'Tina Treasurer', email: `${who}@example.test`, roles: [role], permissions: PERMISSIONS,
    postings: [], zone_leaderships: [], views: ['conference'],
    all_postings: [{ post_type: 'unit', position: role, unit: { id: 2, key: role, name: OFFICE[who], kind: 'office' } }],
  };
};
const OFFICE = { president: "President's Office", treasurer: "Executive Treasurer's Office" };

const district = (id: number, name: string) => ({ id, name, status: 'active', retired_on: null, type: 'urban' });
const ZONES = [
  { id: 1, code: 'CKZ', name: 'Central Kampala Zone', type: 'zone', districts: [district(7, 'Makerere'), district(8, 'Nsambya'), district(9, 'Rubaga')] },
  { id: 2, code: 'MKZ', name: 'Mukono Zone', type: 'zone', districts: [district(10, 'Seeta')] },
  { id: 9, code: 'KS', name: 'Kampala Station', type: 'station', districts: [district(11, 'Central Church Station')] },
];
const TYPES = { church: [{ key: 'organised', name: 'Organized church', retired_on: null }, { key: 'company', name: 'Company', retired_on: null }], district: [{ key: 'urban', name: 'Urban', retired_on: null }, { key: 'rural', name: 'Rural', retired_on: null }] };
const church = (id: number, name: string, type: 'organised' | 'company') => ({ id, district_id: 7, district: 'Makerere', zone: 'Central Kampala Zone', name, type, type_name: type === 'company' ? 'Company' : 'Organized church', active: true, retired_on: null, sort: id });
const CHURCHES = [church(90, 'Kikoni', 'organised'), church(91, 'Wandegeya', 'organised'), church(92, 'Kagugube', 'company')];

const QUARTERS = [1, 2, 3, 4].map((n) => ({ id: n, label: `Q${n} 2026`, starts_on: `2026-${String(n * 3 - 2).padStart(2, '0')}-01`, ends_on: `2026-${String(n * 3).padStart(2, '0')}-28` }));

function dashboard(q: URLSearchParams) {
  const level = q.get('church') ? 'church' : q.get('district') ? 'district' : q.get('zone') ? 'zone' : 'conference';
  const zone = ZONES.find((z) => z.id === Number(q.get('zone'))) ?? (level === 'district' || level === 'church' ? ZONES[0] : null);
  const place = level === 'conference' ? { type: level, id: null, name: null }
    : level === 'zone' ? { type: level, id: zone!.id, name: zone!.name }
      : level === 'district' ? { type: level, id: 7, name: 'Makerere' } : { type: level, id: 90, name: 'Kikoni' };
  const scale = { conference: 1, zone: 0.4, district: 0.12, church: 0.04 }[level];
  const n = (v: number) => Math.round(v * scale);
  const card = (key: string, label: string, value: number, previous: number, unit: string | null, extra: object = {}) => ({
    key, label, value: n(value), previous: n(previous), unit, spark: [previous, value * 0.96, value].map(n), from: '2026-01-01', to: '2026-12-31', source_cycle: null, place, available: true, ...extra,
  });
  const none = level === 'church' ? { available: false, value: null, previous: null, spark: [], target: null } : {};
  const rows = <T,>(list: T[]) => list;
  const bars = level === 'conference' ? {
    tithe_by_zone: ZONES.map((z, i) => ({ zone_id: z.id, code: z.code, name: z.name, received: 420_000_000 - i * 110_000_000, remitted: 360_000_000 - i * 100_000_000 })),
    membership_by_zone: ZONES.map((z, i) => ({ zone_id: z.id, code: z.code, name: z.name, membership: 21000 - i * 6000, share_pct: 40 })),
  } : level === 'zone' ? {
    tithe_by_district: rows(zone!.districts.map((d, i) => ({ district_id: d.id, name: d.name, received: 90_000_000 - i * 20_000_000, remitted: 70_000_000 - i * 15_000_000 }))),
    membership_by_district: zone!.districts.map((d, i) => ({ district_id: d.id, name: d.name, membership: 4200 - i * 900 })),
  } : level === 'district' ? {
    tithe_by_church: CHURCHES.map((c, i) => ({ church_id: c.id, name: c.name, received: 31_000_000 - i * 9_000_000, remitted: 28_000_000 - i * 8_000_000 })),
    membership_by_church: CHURCHES.map((c, i) => ({ church_id: c.id, name: c.name, membership: 900 - i * 250 })),
  } : {};
  return {
    role_view: 'conference',
    context: {
      level, period: { id: 4, label: 'Q4 2026' }, zone: zone ? { id: zone.id, code: zone.code, name: zone.name, type: zone.type } : null,
      district: level === 'district' || level === 'church' ? { id: 7, name: 'Makerere' } : null, church: level === 'church' ? { id: 90, name: 'Kikoni' } : null,
      periods: [], zones: [], views: ['conference'], trend_years: [2026, 2025], year: 2026,
      years: [{ year: 2026, label: '2026', starts_on: '2026-01-01', ends_on: '2026-12-31' }, { year: 2025, label: '2025', starts_on: '2025-01-01', ends_on: '2025-12-31' }],
      quarters: QUARTERS,
    },
    period_summaries: [],
    kpis: [
      card('membership', 'Membership', 52_400, 50_100, null),
      card('tithe', 'Tithe received', 1_240_000_000, 1_105_000_000, 'UGX', { target: { amount: n(1_500_000_000), received: n(1_240_000_000), pct: 82.7 } }),
      card('reports_submitted', 'Reports submitted', 132, 121, null, level === 'church' ? { place: { type: 'district', id: 7, name: 'Makerere' }, value: 4, previous: 3, spark: [2, 3, 4] } : {}),
      card('baptisms', 'Baptisms', 2_310, 2_050, null, none),
    ],
    trend: ['Q1 2026', 'Q2 2026', 'Q3 2026', 'Q4 2026'].map((label, i) => ({ period_id: i + 1, label, membership: n(49_000 + i * 1100), baptisms: level === 'church' ? null : n(480 + i * 60) })),
    submission_status: {
      form_key: 'secretary_stats_q', form_title: "Secretary's Statistical Report", period_label: 'Q4 2026', due_on: '2027-01-05', expected: 5, on_time: 3, late: 1, missing: 0, not_due: 1, waived: 1,
      by_zone: ZONES.map((z) => ({ zone_id: z.id, code: z.code, name: z.name, expected: z.districts.length, on_time: z.id === 1 ? 2 : 1, late: z.id === 1 ? 1 : 0, missing: 0 })),
    },
    ...bars,
  };
}

const counts = (c: Partial<Record<string, number>>) => ({ expected: 0, sent: 0, late: 0, not_submitted: 0, not_due: 0, waived: 0, returned: 0, ...c });
const latest = (i: number, name: string) => ({
  id: 800 + i, reference_no: `CUC-2026-Q4-${i}`, period: { id: 4, label: 'Q4 2026', ends_on: '2026-12-31' },
  subject: { type: 'district', id: 7 + i, name }, zone: { id: 1, name: 'Central Kampala Zone', type: 'zone' },
  submitted_at: `2026-12-2${i}T09:00:00+03:00`, display_status: i === 1 ? 'late' : 'submitted',
});
const routedCard = (key: string, name: string, cycle: string, sections: string[] | null) => ({
  form: { key, title: name.toUpperCase(), display_name: name, cycle }, sections,
  period: { id: 4, label: cycle === 'monthly' ? 'December 2026' : 'Q4 2026', due_on: '2027-01-05', ends_on: '2026-12-31' },
  counts: counts({ expected: 40, sent: 20, late: 3, not_due: 17, waived: 1, returned: 1 }),
  latest: [latest(0, 'Makerere'), latest(1, 'Nsambya'), latest(2, 'Rubaga')],
});
const ROUTED = {
  president: {
    offices: [{
      unit: { id: 2, key: 'president', name: OFFICE.president, kind: 'office' }, owns_published_form: true,
      cards: [routedCard('district_monthly', 'District Leader Monthly Report', 'monthly', null), routedCard('church_monthly', "Quarterly Church Statistics (President's Office)", 'quarterly', null)],
    }],
  },
  treasurer: {
    offices: [{ unit: { id: 3, key: 'executive_treasurer', name: OFFICE.treasurer, kind: 'office' }, owns_published_form: false, cards: [routedCard('district_monthly', 'District Leader Monthly Report', 'monthly', ['a', 'e'])] }],
  },
};

const FORM = { id: 21, key: 'church_monthly', title: "Quarterly Church Statistics (President's Office)" };
export const WAIVER = { id: 55, reason: 'The district is between pastors this quarter.', by: { id: 2, name: 'Pr. Paul President' }, at: '2026-12-20T10:00:00+03:00' };
type Status = 'sent' | 'late' | 'not_submitted' | 'not_due';
const entry = (status: Status, id: number | null, extra: object = {}) => ({
  form: FORM, period: { id: 4, label: 'Q4 2026', due_on: '2026-12-15', ends_on: '2026-12-31' }, status, returned: false, submission_id: id, waiver: null, can_waive: status === 'not_submitted', ...extra,
});
const ROSTER = {
  window: { kind: 'quarter', from: '2026-10-01', to: '2026-12-31', label: '2026-Q4' },
  forms: [{ ...FORM, cycle: 'quarterly', department: { key: 'president', name: OFFICE.president } }],
  zones: [{
    id: 1, code: 'CKZ', name: 'Central Kampala Zone', type: 'zone', counts: counts({ expected: 3, sent: 1, late: 1, not_submitted: 1, waived: 1 }), forms: [],
    districts: [
      { id: 7, name: 'Makerere', counts: counts({ expected: 1, sent: 1 }), forms: [entry('sent', 800)] },
      { id: 8, name: 'Nsambya', counts: counts({ expected: 1, late: 1 }), forms: [entry('late', 801)] },
      { id: 9, name: 'Rubaga', counts: counts({ expected: 1, not_submitted: 1 }), forms: [entry('not_submitted', null)] },
      { id: 12, name: 'Kawempe', counts: counts({ waived: 1 }), forms: [entry('not_submitted', null, { waiver: WAIVER })] },
    ],
  }, { id: 9, code: 'KS', name: 'Kampala Station', type: 'station', counts: counts({ expected: 1, sent: 1 }), forms: [], districts: [{ id: 11, name: 'Central Church Station', counts: counts({ expected: 1, sent: 1 }), forms: [entry('sent', 803)] }] }],
  totals: counts({ expected: 4, sent: 2, late: 1, not_submitted: 1, waived: 1 }),
};

const pastor = (user_id: number, name: string, position: string, at: { id: number; name: string } | null) => ({ user_id, name, position, phone: `+256 700 00000${user_id % 10}`, email: `pastor${user_id}@example.test`, church: at, since: '2025-01-01' });
const HEAD = pastor(31, 'Pr. John Ssali', 'district_pastor', null);
const DISTRICT = {
  district: { id: 7, zone_id: 1, zone: 'Central Kampala Zone', name: 'Makerere', type: 'urban', type_name: 'Urban', retired_on: null, status: 'active', church_count: 3 },
  zone: { id: 1, code: 'CKZ', name: 'Central Kampala Zone', type: 'zone' }, heading_pastor: HEAD,
  pastors: [HEAD, pastor(44, 'Pr. Ann Nambi', 'associate_pastor', { id: 90, name: 'Kikoni' })],
  churches: CHURCHES, meta: { types: TYPES }, can: { rename: true, rename_churches: true },
};

const named = (id: number, name: string) => ({ id, name });
const posting = (position: string, extra: object) => ({ post_type: 'district', position, target: null, zone: null, district: null, church: null, unit: null, ...extra });
const STAFF = [
  { id: 31, name: 'Pr. John Ssali', roles: ['district_pastor'], postings: [posting('district_pastor', { zone: named(1, 'Central Kampala Zone'), district: named(7, 'Makerere') })], phone: '+256 700 000001', email: 'john@example.test' },
  { id: 44, name: 'Pr. Ann Nambi', roles: ['associate_pastor'], postings: [posting('associate_pastor', { zone: named(1, 'Central Kampala Zone'), district: named(7, 'Makerere'), church: named(90, 'Kikoni') })], phone: '+256 700 000004', email: 'ann@example.test' },
  { id: 52, name: 'Mary Nakato', roles: ['church_treasurer'], postings: [posting('church_treasurer', { post_type: 'church', zone: named(1, 'Central Kampala Zone'), district: named(7, 'Makerere'), church: named(91, 'Wandegeya') })], phone: '+256 700 000005', email: null },
  { id: 60, name: 'Dan Director', roles: ['departmental_director'], postings: [posting('director', { post_type: 'unit', unit: { id: 4, key: 'youth', name: 'Youth Ministries' } })], phone: null, email: 'dan@example.test' },
];

export async function mockP8(page: Page, who: P8Who = 'president'): Promise<{ requests: { method: string; path: string; search: string; body: unknown }[] }> {
  const requests: { method: string; path: string; search: string; body: unknown }[] = [];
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
    requests.push({ method: req.method(), path: p, search: url.search, body: req.postData() ? req.postDataJSON() : null });
    const json = (body: unknown, status = 200) => route.fulfill({ status, headers: cors, contentType: 'application/json', body: JSON.stringify(body) });
    if (p === 'me') return json({ user: officer(who) });
    if (p === 'config') return json(CONFIG);
    if (p.startsWith('i18n/')) return json({ locale: p.slice(5), version: 'v-test-1', app: {}, term: {} });
    if (p === 'dashboard') return json(dashboard(q));
    if (p === 'directory/org') return json({ zones: ZONES });
    if (p === 'churches') return json({ data: CHURCHES, meta: { types: TYPES } });
    if (p === 'reports/routed') return json(ROUTED[who]);
    if (p === 'submissions/roster') return json(ROSTER);
    if (p === 'forms') return json({ data: [{ key: FORM.key, name: FORM.title, cycle: 'quarterly', subject_level: 'district', department: OFFICE.president, department_key: 'president', owned: who === 'president' }] });
    if (/^submissions\/\d+\/paper$/.test(p)) return json({ paper: paperModel({ rows: 10 }) });
    if (p === 'districts/7' && req.method() === 'GET') return json(DISTRICT);
    if (p === 'staff') return json({ data: q.get('role') ? STAFF.filter((s) => s.roles.includes(q.get('role')!)) : STAFF, meta: { current_page: 1, last_page: q.get('role') ? 1 : 2, per_page: 4, total: q.get('role') ? 1 : 6 } });
    if (req.method() === 'GET') return json({ data: [], unread: 0 });
    return json({});
  });
  return { requests };
}
