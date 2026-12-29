import type { Page } from '@playwright/test';

import { mockAccounts } from './p9-accounts-mocks';
import { API } from './p8-mocks';
import { CONFIG, USER } from './p2-mocks';

/**
 * Mocked API for the console and configuration screens (L248, L249, L250, L254, L255), layered on the accounts
 * and phase 8 mocks. Shapes follow API_CONTRACT.md "Phase 9". All names and figures are made up.
 */
const at = (days: number) => new Date(Date.now() + days * 86_400_000).toISOString();
const day = (days: number) => at(days).slice(0, 10);
const named = (id: number, name: string) => ({ id, name });
const HELP = { name: 'CUC ICT desk', phone: '+256 700 111222', email: 'help@example.test' };
const config = { ...CONFIG, organisation: { ...CONFIG.organisation, help: HELP, privacy_published: false } };

export const ADMIN = {
  ...USER,
  permissions: ['users.manage', 'users.approve', 'departments.manage', 'delegations.manage', 'postings.manage', 'edit_requests.decide', 'audit.view', 'staff.view', 'structure.manage', 'structure.rename', 'settings.manage', 'reporting_policies.manage', 'currencies.manage', 'backups.manage', 'forms.design', 'announcements.send', 'interventions.request', 'data.purge', 'support.manage'],
  postings: [], zone_leaderships: [],
};

const OVERVIEW = {
  attention: { backup_never_downloaded: false, backup_days_since_download: 9 },
  queues: { registrations: 3, edit_requests: 1, postings_to_fix: 4, form_requests: 2, interventions: { pending: 1, live: 1 }, backups: { failed: false, overdue: true, restore_test_due: true }, support_issues: 2, locked_accounts: 1, deletion_requests: 1 },
  users: { active: 214, pending: 3 }, teams: { departments: 12, active_delegations: 2 }, reference: { default_currency: 'UGX' },
  forms: { published: 9, draft_versions: 1 }, system: { last_backup_days: 2, storage_used_pct: 41 },
};

const backup = (id: number, patch: Record<string, unknown> = {}) => ({
  id, status: 'succeeded', trigger: 'schedule', file_name: `cuc-backup-2026122${id}-230000.sql.gz.enc`, started_at: at(-id), finished_at: at(-id), duration_ms: 41200,
  size: 18_311_022, sha256: 'x', encrypted: true, error_code: null, manifest: { tables: 61, rows: 120400 }, created_by: null, downloaded_at: null, last_restore_test: null, ...patch,
});
const BACKUPS = {
  data: [backup(3), backup(4, { status: 'failed', error_code: 'disk_full', size: null, file_name: null }), backup(5, { trigger: 'manual', created_by: named(1, 'Ivy Admin'), downloaded_at: at(-4), last_restore_test: { id: 1, tested_on: day(-100), result: 'passed' } }), backup(6, { encrypted: false, file_name: 'cuc-backup-old.sql.gz' })],
  summary: { last_success_at: at(-3), last_failure_at: at(-4), overdue: true, restore_test_due: true, last_restore_test: { id: 1, tested_on: day(-100), result: 'passed' } },
  meta: { total: 4, current_page: 1, last_page: 1, per_page: 25 },
};

const POLICIES = {
  data: [
    { id: 1, scope: 'cycle', cycle: 'monthly', form: null, key: 'due_rule', value: { type: 'days_after_end', days: 5 }, effective_from: day(-200), note: null, approval: { by: 'CUC Executive Committee', reference: 'MIN 41/2026', on: day(-210) } },
    { id: 2, scope: 'cycle', cycle: 'monthly', form: null, key: 'due_rule', value: { type: 'days_after_end', days: 10 }, effective_from: day(20), note: null, approval: { by: 'CUC Executive Committee', reference: 'MIN 77/2026', on: day(-3) } },
    { id: 3, scope: 'cycle', cycle: 'quarterly', form: null, key: 'send_gate_monthly_forms', value: ['church_monthly'], effective_from: '2000-01-01', note: null, approval: null },
  ],
  defaults: { send_gate_monthly_forms: [], send_gate: { monthly: 'any_time' }, due_rule: { type: 'days_after_end', days: 5 }, reminders: { start_days_before: 7, every_days: 1, continue_days_after: 5, weekdays: null }, 'reminders.weekly': { start_days_before: 2, every_days: 1, continue_days_after: 5, weekdays: ['fri', 'sat'] }, edit_window_hours: 48 },
};

const DEPARTMENTS = [
  { id: 2, key: 'president', name: "President's Office", members: 1, kind: 'office', sort: 1, retired_on: null },
  { id: 4, key: 'youth', name: 'Youth Ministries', members: 1, kind: 'department', sort: 4, retired_on: null },
  { id: 5, key: 'music', name: 'Music', members: 0, kind: 'department', sort: 5, retired_on: null },
  { id: 6, key: 'temperance', name: 'Temperance', members: 0, kind: 'department', sort: 6, retired_on: day(-40) },
];
const CURRENCIES = [
  { id: 1, code: 'UGX', name: 'Uganda Shilling', symbol: 'USh', decimals: 0, is_default: true, active: true },
  { id: 2, code: 'USD', name: 'US Dollar', symbol: '$', decimals: 2, is_default: false, active: true },
];

const item = (key: string, type: string, value: unknown, extra: object = {}) => ({ key, type, value, default: value, public: false, applies: 'now', pending: null, ...extra });
const SETTINGS = {
  settings: { name: 'Central Uganda Conference', logo_url: null, default_language: 'en', default_currency: 'UGX', due_offset_days: 7, reminder_days_before: [3], reminder_days_after: [2] },
  groups: [
    { key: 'organisation', items: [item('org.name', 'string', 'Central Uganda Conference'), item('help.contact_name', 'string', HELP.name), item('help.contact_phone', 'string', HELP.phone), item('help.contact_email', 'email', HELP.email)] },
    { key: 'session', items: [item('session.web_idle_minutes_privileged', 'integer', 15), item('session.web_idle_minutes_other', 'integer', 30), item('session.native_days', 'integer', 30)] },
    { key: 'security', items: [item('security.second_step_extra_roles', 'roles', ['departmental_director'], { options: ['officer_assistant', 'departmental_director', 'zone_leader', 'delegated_user'] })] },
    { key: 'backups', items: [item('backups.keep_daily', 'integer', 14), item('backups.keep_monthly', 'integer', 12)] },
    { key: 'privacy', items: [item('privacy.policy', 'localized_text', {})] },
  ],
};

const DELETION = { id: 7, status: 'pending', account: { id: 52, name: 'Mary Nakato', roles: ['church_treasurer'] }, reason: 'I have moved to another conference.', requested_at: at(-2), decided_at: null, decided_by: null, note: null };
const DIRECTORY = {
  conferences: [{ id: 1, name: 'Central Uganda Conference', zones: [{ id: 1, code: 'CKZ', name: 'Central Kampala Zone', type: 'zone', districts: [{ id: 7, name: 'Makerere', churches: [{ id: 90, name: 'Kikoni' }] }] }] }],
};

type Seen = { method: string; path: string; search: string; body: unknown };
const cors = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };

const row = (id: number, action: string, category: string, patch: Record<string, unknown> = {}) => ({
  id, at: at(-id / 10), action, category, user: named(1, 'Ivy Admin'), subject: { type: 'user', id: 52 }, ip: '102.134.10.7', user_agent: 'Mozilla/5.0', meta: {}, redacted: [], ...patch,
});
const AUDIT = [
  row(1, 'submission.return', 'reports', { subject: { type: 'submission', id: 311 }, meta: { note: null, reference_no: 'CUC-2026-000311' }, redacted: ['note'] }),
  row(2, 'role.grant', 'roles', { meta: { role: 'zone_leader', via: 'posting' } }),
  row(3, 'auth.login_failed', 'sign_in', { user: null }),
  row(4, 'settings.update', 'configuration', { subject: { type: null, id: null }, meta: { key: 'org.name', old: 'CUC', new: 'Central Uganda Conference' } }),
];
const PAGE = (data: unknown[]) => ({ data, meta: { current_page: 1, last_page: 1, per_page: 50, total: data.length } });
const SECURITY = {
  counts: { failed_sign_ins: 31, lockouts: 2, new_devices: 6, second_step_failures: 1 },
  warnings: [
    { kind: 'address_failures', ip: '41.210.1.9', count: 24, from: at(-1.05), to: at(-1) },
    { kind: 'new_devices', user: named(52, 'Mary Nakato'), count: 4, day: day(-2) },
  ],
};
const ROLES = { roles: [
  { role: 'it_admin', label: 'IT Administrator', permissions: ['users.manage', 'audit.view', 'settings.manage', 'support.manage'], second_step_required: true },
  { role: 'zone_leader', label: 'Zone Leader', permissions: ['reports.fill.zone', 'reports.view.zone', 'reports.export'], second_step_required: false },
  { role: 'delegated_user', label: 'Delegated User', permissions: [], second_step_required: false },
] };
const STATUS = {
  checked_at: at(0), versions: { app: '1.0.0', php: '8.3.14', laravel: '12.4.0', database: '10.11.8-MariaDB' },
  database: { size_bytes: 52_428_800, pending_migrations: 1 }, storage: { free_bytes: 8 * 1024 ** 3, total_bytes: 20 * 1024 ** 3, used_pct: 60 },
  queue: { pending: 2, oldest_pending_at: at(-0.01), failed: 1, last_failed_at: at(-1) }, scheduler: { last_tick_at: at(-0.02), ok: false },
  tasks: [
    { command: 'backup:run', schedule: 'daily 02:00', last_started_at: at(-1), last_finished_at: at(-1), last_result: 'success', last_duration_ms: 41200 },
    { command: 'reminders:send', schedule: 'hourly', last_started_at: at(-0.1), last_finished_at: at(-0.1), last_result: 'failure', last_duration_ms: 900 },
    { command: 'accounts:lift-suspensions', schedule: 'daily 00:10', last_started_at: null, last_finished_at: null, last_result: null, last_duration_ms: null },
  ],
  backup: { last_status: 'succeeded', last_success_at: at(-1), overdue: false },
  integrations: { mail: { configured: true, mailer: 'smtp' }, push: { native: true, web: false }, pdf: { ok: true }, excel: { ok: true }, storage: { writable: true }, sms: { status: 'future' } },
  release: { version: '1.0.0', commit: '6fbc9d0', built_at: at(-9), deployed_at: at(-8) }, environment: { name: 'production', debug: false },
};
const issue = (id: number, patch: Record<string, unknown> = {}) => ({
  id, title: 'Cannot sign in on the new phone', category: 'sign_in', status: 'open', description: 'The code by email does not arrive.', resolution: null,
  reporter: { user: null, name: 'Elder Kato' }, account: named(52, 'Mary Nakato'), reference_no: null, created_by: named(1, 'Ivy Admin'), created_at: at(-2), updated_at: at(-1),
  escalated_at: null, resolved_at: null, resolved_by: null, ...patch,
});
const ISSUES = [issue(12), issue(11, { title: 'Upload stops at half', category: 'upload', status: 'escalated', account: null, escalated_at: at(-1) })];

/** `signedIn: false` answers only the public reads, with no stored token; `as` changes who is signed in. */
export async function mockConsole(page: Page, signedIn = true, as: Partial<typeof ADMIN> = {}): Promise<{ requests: Seen[] }> {
  const requests: Seen[] = signedIn ? (await mockAccounts(page)).requests : [];
  if (!signedIn) {
    await page.context().addInitScript((api) => {
      window.localStorage.setItem('api_base', api);
      window.localStorage.setItem('cuc_pref_theme', 'system');
    }, API);
  }
  let mine: Record<string, unknown> | null = null;
  // L263.1: a system owner is given the backups queue and the caller's own interventions, not the IT admin's counts.
  const overview = as.roles?.includes('system_owner')
    ? { queues: { interventions: { pending: 0, live: 0 }, backups: { failed: false, overdue: false, restore_test_due: true } }, system: OVERVIEW.system }
    : OVERVIEW;
  await page.route(`${API}/**`, async (route) => {
    const req = route.request();
    if (req.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: cors });
    const url = new URL(req.url());
    const p = url.pathname.replace('/api/v1/', '');
    const get = req.method() === 'GET';
    const body = req.postData() ? req.postDataJSON() : null;
    const json = (data: unknown, status = 200) => route.fulfill({ status, headers: cors, contentType: 'application/json', body: JSON.stringify(data) });
    const seen = () => requests.push({ method: req.method(), path: p, search: url.search, body });
    const answer = (data: unknown, status = 200) => { seen(); return json(data, status); };
    const refuse = (code: string, details?: unknown, status = 409) => answer({ error: { code, message: 'Refused.', details } }, status);

    if (p === 'config') return answer(config);
    if (p.startsWith('i18n/')) return answer({ locale: p.slice(5), version: 'v-test-1', app: {}, term: {} });
    if (p === 'privacy') return answer({ text: null, updated_at: null });
    if (p === 'directory/registration') return answer(DIRECTORY);
    if (p === 'auth/register') return answer({ status: 'pending' }, 201);
    if (!signedIn) return route.fulfill({ status: 401, headers: cors, contentType: 'application/json', body: '{"error":{"code":"unauthenticated","message":"x"}}' });

    if (p === 'me') return answer({ user: { ...ADMIN, ...as } });
    if (p === 'admin/overview') return answer(overview);
    if (p === 'backups') return get ? answer(BACKUPS) : refuse('backup_running');
    if (p === 'admin/reporting-policies/preview') return answer({ effective_from: day(20), periods: [{ id: 1, label: 'February 2027' }, { id: 2, label: 'March 2027' }], forms: ['church_monthly', 'district_monthly'] });
    if (p === 'admin/reporting-policies') return get ? answer(POLICIES) : answer({ policy: POLICIES.data[1] });
    if (p === 'design/forms') return answer({ data: [{ key: 'church_monthly', name: 'Church monthly report', cycle: 'monthly', published_version: 1 }, { key: 'district_monthly', name: 'District monthly report', cycle: 'monthly', published_version: 2 }] });
    if (p === 'admin/departments' && get) return answer({ data: url.searchParams.get('include_retired') === '1' ? DEPARTMENTS : DEPARTMENTS.filter((d) => !d.retired_on) });
    if (p === 'admin/departments/5/retire') return refuse('department_in_use', { members: 0, forms: ['music_q'] });
    if (/^admin\/departments\/\d+\/history$/.test(p)) return answer({ data: [{ id: 2, action: 'department.update', at: at(-12), by: named(1, 'Ivy Admin'), before: { name: 'Youth' }, after: { name: 'Youth Ministries' } }] });
    // POST, PUT, retire and restore answer the whole row.
    if (p === 'admin/departments' && !get) return answer({ department: { ...DEPARTMENTS[2], id: 9, members: 0, ...body } }, 201);
    if (/^admin\/departments\/\d+(\/retire|\/restore)?$/.test(p)) return answer({ department: DEPARTMENTS[1] });
    if (p === 'admin/currencies' && get) return answer({ data: CURRENCIES });
    if (p === 'admin/currencies/1' && body && body.is_default === false) return refuse('default_currency_required', undefined, 422);
    if (p.startsWith('admin/currencies')) return answer({ currency: CURRENCIES[1] });
    if (p === 'admin/settings/history') return answer({ data: [{ key: url.searchParams.get('key'), at: at(-6), by: named(1, 'Ivy Admin'), old: [], new: ['departmental_director'], applies_from: null }], meta: { total: 1, current_page: 1, last_page: 1 } });
    if (p === 'admin/settings') return answer(SETTINGS);
    if (p === 'admin/deletion-requests') return answer({ data: [DELETION], meta: { total: 1, current_page: 1, last_page: 1 } });
    if (p.startsWith('admin/deletion-requests/')) return answer({ ok: true });
    if (p === 'admin/audit-logs') return answer(PAGE(AUDIT));
    if (p === 'admin/audit-logs/actions') return answer({ categories: ['sign_in', 'roles', 'reports'], actions: AUDIT.map((a) => ({ action: a.action, category: a.category })) });
    if (p === 'admin/audit-logs/export.xlsx') { seen(); return route.fulfill({ status: 200, headers: cors, contentType: 'application/octet-stream', body: 'xlsx' }); }
    if (p === 'admin/security/summary') return answer(SECURITY);
    if (p === 'admin/security/events') return answer(PAGE([AUDIT[2], row(5, 'auth.new_device', 'sign_in', { user: named(52, 'Mary Nakato') })]));
    if (p === 'admin/roles') return answer(ROLES);
    if (p === 'admin/system/status') return answer(STATUS);
    if (p === 'admin/system/releases') return answer({ data: [STATUS.release, { version: '0.9.0', commit: 'a1b2c3d', built_at: at(-40), deployed_at: at(-39) }] });
    if (p === 'admin/system/mail-test') return answer({ sent_to: 'i\u2022\u2022\u2022@e\u2022\u2022\u2022.test' }, 202);
    if (p === 'admin/support-issues') return get ? answer(PAGE(url.searchParams.get('category') === 'security' ? [] : ISSUES)) : answer({ issue: issue(13, body as Record<string, unknown>) }, 201);
    if (/^admin\/support-issues\/\d+$/.test(p)) return answer({ issue: issue(12) });
    if (/^backups\/\d+\/restore-tests$/.test(p)) return answer({ restore_test: { id: 2, backup_id: 3, tested_on: day(0), result: 'passed', notes: body.notes ?? null, by: named(9, 'Sam Owner') } }, 201);
    if (p === 'me/deletion-request') {
      if (get) return answer({ deletion_request: mine });
      // A withdrawn request is still the newest one the GET gives.
      if (req.method() === 'DELETE') { mine = { ...mine, status: 'withdrawn', decided_at: at(0) }; return answer({ ok: true }); }
      if (body.password !== 'Secret123!') return answer({ error: { code: 'current_password_wrong', message: 'The password is wrong.', details: { field: 'password' } } }, 422);
      mine = { id: 7, status: 'pending', requested_at: at(0), decided_at: null, note: null };
      return answer({ deletion_request: { id: 7, status: 'pending', requested_at: at(0) } }, 201);
    }
    return route.fallback();
  });
  return { requests };
}
