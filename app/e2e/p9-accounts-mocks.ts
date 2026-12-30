import type { Page } from '@playwright/test';

import { API, mockP8 } from './p8-mocks';
import { USER } from './p2-mocks';

/**
 * Mocked API for the accounts, postings, edit request and account change screens (L246, L247). Shapes follow
 * API_CONTRACT.md "Phase 9"; the rest of the app is answered by the phase 8 mocks. All names are made up.
 */
const at = (days: number) => new Date(Date.now() + days * 86_400_000).toISOString();
const day = (days: number) => at(days).slice(0, 10);
const named = (id: number, name: string) => ({ id, name });

const row = (id: number, name: string, roles: string[], extra: Record<string, unknown> = {}) => ({
  id, name, email: `user${id}@example.test`, phone: `+256 700 0000${id}`, status: 'approved', roles, district: 'Makerere', zone: 'Central Kampala Zone',
  last_login_at: at(-2), last_activity_at: at(-1), suspended_until: null, second_step: { required: false, enabled: false }, locked: false, privileged: false, can: { manage: true }, ...extra,
});
const USERS = [
  row(31, 'Pr. John Ssali', ['district_pastor']),
  row(44, 'Pr. Ann Nambi', ['associate_pastor'], { locked: true }),
  row(52, 'Mary Nakato', ['church_treasurer'], { status: 'suspended', suspended_until: day(20) }),
  row(70, 'Pr. Paul President', ['president'], { district: null, zone: null, privileged: true, can: { manage: false }, second_step: { required: true, enabled: true } }),
  row(80, 'Ivan Other Admin', ['it_admin'], { district: null, zone: null, status: 'deactivated', last_activity_at: null, second_step: { required: true, enabled: false } }),
];

const OPTIONS = [
  { role: 'district_pastor', label: 'District Pastor', steps: ['zone', 'district'], optional: ['church', 'zone_leader'], positions: ['district_pastor'], privileged: false, can_create: true },
  { role: 'associate_pastor', label: 'Associate Pastor', steps: ['zone', 'district'], optional: ['church'], positions: ['associate_pastor'], privileged: false, can_create: true },
  { role: 'church_treasurer', label: 'Church Treasurer', steps: ['zone', 'district', 'church'], optional: [], positions: ['church_treasurer', 'assistant_treasurer'], privileged: false, can_create: true },
  { role: 'zone_leader', label: 'Zone Leader', steps: ['zone'], optional: ['district'], positions: ['zone_leader'], privileged: false, can_create: true },
  { role: 'departmental_director', label: 'Departmental Director', steps: ['department'], optional: [], positions: ['director'], privileged: false, can_create: true },
  { role: 'president', label: 'President', steps: [], optional: [], positions: ['holder'], privileged: true, can_create: false },
];

const SECURITY = (locked: boolean) => ({
  status: 'approved', suspended_until: null, last_login_at: at(-2), last_activity_at: at(-1),
  lockout: { locked, until: locked ? at(0.02) : null, level: locked ? 1 : 0, second_step_locked_until: null },
  second_step: { required: true, enabled: true, confirmed_at: at(-30), recovery_codes_left: 8, email_fallback_blocked_until: null },
  sessions: [
    { id: 51, client: 'android', label: 'Samsung SM-A515F', ip_hint: '41.210.x.x', created_at: at(-20), last_used_at: at(-1), expires_at: at(60) },
    { id: 52, client: 'web', label: 'Chrome on Windows', ip_hint: '197.239.x.x', created_at: at(-3), last_used_at: at(-2), expires_at: at(1) },
  ],
  recent_sign_ins: [
    { at: at(-1), result: 'success', method: 'totp', client: 'android', label: 'Samsung SM-A515F', ip_hint: '41.210.x.x', new_device: false },
    { at: at(-4), result: 'failed', method: 'password', client: 'web', label: 'Chrome on Windows', ip_hint: '197.239.x.x', new_device: true },
  ],
});

const CAN = { end: true, transfer: true };
const posting = (id: number, user: { id: number; name: string }, position: string, post_type: string, extra: Record<string, unknown> = {}) => ({
  id, user, post_type, position, district: named(7, 'Makerere'), church: null, zone: null, unit: null, status: 'active', starts_on: '2025-01-01', ends_on: null, handover_from_id: null, end_reason: null, can: CAN, ...extra,
});
const POSTINGS = [
  posting(1, named(31, 'Pr. John Ssali'), 'district_pastor', 'district'),
  posting(2, named(44, 'Pr. Ann Nambi'), 'associate_pastor', 'district', { church: named(90, 'Kikoni') }),
  posting(3, named(52, 'Mary Nakato'), 'church_treasurer', 'church', { church: named(91, 'Wandegeya') }),
];
const TO_FIX = [
  { post_type: 'district', target: named(8, 'Nsambya'), position: 'district_pastor', holders: 0, expected: 1, code: 'post_vacant', postings: [] },
  { post_type: 'district', target: named(7, 'Makerere'), position: 'district_pastor', holders: 2, expected: 1, code: 'post_over_filled', postings: [
    { id: 1, user: { id: 31, name: 'Pr. John Ssali', status: 'approved' }, starts_on: '2025-01-01', can: CAN },
    { id: 4, user: { id: 33, name: 'Pr. Sam Kato', status: 'approved' }, starts_on: '2026-10-01', can: CAN },
  ] },
  { post_type: 'church', target: named(91, 'Wandegeya'), position: 'church_treasurer', holders: 0, expected: 1, code: 'post_vacant', postings: [{ id: 3, user: { id: 52, name: 'Mary Nakato', status: 'suspended' }, starts_on: '2025-01-01', can: CAN }] },
];

const request = (id: number, status: string, extra: Record<string, unknown> = {}) => ({
  id, status, form: "Monthly District Leader's Report", form_display_name: 'District Leader Monthly Report', period: 'November 2026', subject: 'Makerere', reference_no: `CUC/DM/2026/0004${id}`,
  requester: named(31, 'Pr. John Ssali'), reason: 'The baptisms figure in section B was entered wrongly.', requested_at: at(-1),
  decided_at: null, grant_ends_at: null, decided_by: null, decision_note: null, grant_hours: null, ended_early: false, ...extra,
});

const CHANGES = [
  { id: 1, kind: 'account_changed_by_admin', via: 'app', at: at(-1), change: 'password_reset', account: { id: 31, name: 'Pr. John Ssali', roles: ['district_pastor'] }, by: named(1, 'Ivy Admin'), posting: null },
  { id: 2, kind: 'account_changed_by_admin', via: 'app', at: at(-5), change: 'posting_changed', account: { id: 44, name: 'Pr. Ann Nambi', roles: ['associate_pastor'] }, by: named(1, 'Ivy Admin'), posting: { post_type: 'district', position: 'associate_pastor', target: { type: 'district', id: 7, name: 'Makerere' } } },
  { id: 3, kind: 'account_changed_by_admin', via: 'app', at: at(-9), change: 'created', account: { id: 52, name: 'Mary Nakato', roles: ['church_treasurer'] }, by: named(1, 'Ivy Admin'), posting: { post_type: 'church', position: 'church_treasurer', target: { type: 'church', id: 91, name: 'Wandegeya' } } },
  { id: 4, kind: 'account_changed_by_owner', via: 'portal', at: at(-11), change: 'email_changed', account: { id: 61, name: 'Pr. Paul Okello', roles: ['executive_treasurer'] }, by: named(7, 'Sam Owner'), posting: null },
  { id: 5, kind: 'account_changed_by_owner', via: 'console', at: at(-12), change: 'reactivated', account: { id: 62, name: 'Jane Auma', roles: ['president'] }, by: { id: null, name: 'Sam Owner' }, posting: null },
];

const paged = (data: unknown[], last = 1, total = data.length) => ({ data, meta: { current_page: 1, last_page: last, per_page: 25, total } });

export async function mockAccounts(page: Page, side: 'admin' | 'officer' = 'admin') {
  const { requests } = await mockP8(page);
  const me = {
    ...USER,
    ...(side === 'admin'
      ? { permissions: ['users.manage', 'users.approve', 'departments.manage', 'delegations.manage', 'postings.manage', 'edit_requests.decide', 'audit.view', 'staff.view'], roles: ['it_admin'] }
      : { name: 'Pr. Paul President', roles: ['president'], permissions: ['reports.view.all', 'staff.view', 'account_changes.view'], views: ['conference'] }),
    postings: [], zone_leaderships: [],
  };
  await page.route(`${API}/**`, async (route) => {
    const req = route.request();
    const cors = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
    const url = new URL(req.url());
    const p = url.pathname.replace('/api/v1/', '');
    const mine = p === 'me' || p.startsWith('admin/') || p.startsWith('registrations') || p === 'staff/account-changes';
    if (req.method() === 'OPTIONS' || !mine) return route.fallback();
    const body = req.postData() ? req.postDataJSON() : null;
    requests.push({ method: req.method(), path: p, search: url.search, body });
    const json = (data: unknown, status = 200) => route.fulfill({ status, headers: cors, contentType: 'application/json', body: JSON.stringify(data) });
    const get = req.method() === 'GET';

    if (p === 'me') return json({ user: me });
    if (p === 'admin/users/form-options') return json({ roles: OPTIONS });
    if (p === 'admin/users' && get) return json({ data: USERS, current_page: 1, last_page: 3, per_page: 25, total: 61 });
    const warn = () => json({ error: { code: 'posting_warnings', message: 'x', details: { warnings: ['post_over_filled'] } } }, 409);
    if (p === 'admin/users' && body.role === 'district_pastor' && !body.acknowledge_warnings) return warn();
    if (p === 'admin/users') return json({ user: { ...USERS[0], id: 31 }, temporary_password: 'Kampala-4821-qzr', temporary_password_expires_at: at(3), warnings: [] }, 201);
    if (/^admin\/users\/\d+\/posting$/.test(p) && !body.acknowledge_warnings) return warn();
    const user = /^admin\/users\/(\d+)(\/(.+))?$/.exec(p);
    if (user) {
      const found = USERS.find((u) => u.id === Number(user[1])) ?? USERS[0]!;
      if (user[3] === 'security') return json(SECURITY(found.locked));
      if (!get) {
        if (user[3] === 'sign-out') return json({ revoked: 2 });
        if (user[3] === 'unlock') return json({ ok: true });
        if (user[3] === 'reset-password') return json({ temporary_password: 'Kampala-4821-qzr', temporary_password_expires_at: at(3) });
        return json(user[3] === 'posting' ? { user: found, warnings: [] } : { user: found });
      }
      return json({ user: { ...found, suspension_reason: found.status === 'suspended' ? 'On study leave' : null, departments: [], postings: [{ id: 1, post_type: 'district', district: 'Makerere', zone: 'Central Kampala Zone', church: null, position: 'district_pastor', status: 'active', starts_on: '2025-01-01', ends_on: null }] } });
    }
    if (p === 'admin/departments') return json({ data: [{ id: 4, key: 'youth', name: 'Youth Ministries', members: 1, kind: 'department', sort: 4, retired_on: null }] });
    if (p === 'admin/departments/4/members') return get ? json({ data: [{ id: 9, user_id: 60, name: 'Dan Director', email: 'dan@example.test' }] }) : json({ ok: true });
    if (p === 'admin/postings/to-fix') return json({ data: TO_FIX });
    if (p === 'admin/postings' && get) {
      return json(paged(POSTINGS, 2, 61));
    }
    if (p === 'admin/postings/transfer' && !body.acknowledge_warnings) return json({ error: { code: 'posting_warnings', message: 'x', details: { warnings: ['post_over_filled'] } } }, 409);
    if (p.startsWith('admin/postings')) return json({ posting: POSTINGS[0], warnings: [] }, 201);
    if (p === 'admin/edit-requests') {
      const status = url.searchParams.get('status');
      return json(paged(status === 'granted'
        ? [request(2, 'granted', { decided_at: at(-0.1), grant_ends_at: at(0.9), decided_by: named(1, 'Ivy Admin'), grant_hours: 24 })]
        : [request(1, 'pending')]));
    }
    if (p.startsWith('admin/edit-requests/')) return json({ edit_request: request(1, 'granted') });
    if (p === 'registrations') return json({ data: [{ id: 90, name: 'Pr. New Person', email: 'new@example.test', phone: '+256 700 000009', requested_at: at(-2), district: 'Seeta', zone: 'Mukono Zone', position: 'district_pastor', conflict: false }] });
    if (p.startsWith('registrations/')) return json({ ok: true });
    if (p === 'staff/account-changes') return json(paged(CHANGES));
    if (p === 'admin/zone-leaders' || p === 'admin/assistants' || p === 'admin/delegations') return json(get ? { data: [] } : { ok: true });
    return route.fallback();
  });
  return { requests };
}
