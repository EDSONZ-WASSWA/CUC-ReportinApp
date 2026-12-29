import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { expect as baseExpect, test, type APIRequestContext, type Browser, type BrowserContext, type Page } from '@playwright/test';

import { apiToken, uiSignIn } from './second-step';

/**
 * Phase 9 against a real API and a scratch database (no mocks). Skipped unless P9_E2E=1.
 *   P9_E2E=1 E2E_BASE_URL=http://127.0.0.1:8082 E2E_API_BASE_URL=http://127.0.0.1:8001/api/v1 \
 *     npx playwright test e2e/p9-real.spec.ts --project=desktop
 * The scratch database (P9_DB, a name ending in "p9shots") holds `migrate:fresh --seed`, ChurchRegisterSeeder,
 * DemoDataSeeder, api/provision-e2e.php and tools/e2e-enrol-second-step.php.
 * No seeded form holds members' giving by name, so the intervention test marks one section of one report as such
 * on the scratch database, and puts it back.
 * Output: design/p9/real-*.png (gitignored).
 */
const ENABLED = !!process.env.P9_E2E;
const API = process.env.E2E_API_BASE_URL ?? 'http://127.0.0.1:8001/api/v1';
const BASE = process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8082';
const DB = process.env.P9_DB ?? 'cuc_v3_p9shots';
const MARIADB = process.env.P9_MARIADB ?? 'C:/Program Files/MariaDB 13.0/bin/mariadb.exe';
const OUT = process.env.P9_REAL_DIR ?? path.resolve(__dirname, '../../design/p9');
const SLOW = 180_000;
const expect = baseExpect.configure({ timeout: SLOW });

const ADMIN = { id: 'admin@cuc.org', pw: 'demo123' };
const PRESIDENT = { id: 'president@cuc.org', pw: 'demo123' };
// The e2e-only account of api/provision-e2e.php: asking to delete it disturbs no seeded person.
const PASTOR = { id: 'test.pastor@example.test', pw: 'Pastor-Test1' };
type Who = typeof ADMIN;

const NAME = 'Zebedee Mukasa-Hidden';

function sql(query: string): string[][] {
  if (!/p9shots$/.test(DB)) throw new Error(`refusing database ${DB}`);
  const out = execFileSync(MARIADB, ['--skip-ssl', '-uroot', '--default-character-set=utf8mb4', '--batch', '--raw', '-N', DB], { input: query, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  return out.split(/\r?\n/).filter(Boolean).map((l) => l.split('\t'));
}
const hex = (text: string) => `CONVERT(0x${Buffer.from(text, 'utf8').toString('hex')} USING utf8mb4)`;

const tokenFor = (request: APIRequestContext, who: Who) => apiToken(request, API, who.id, who.pw, 'p9-real', SLOW);

async function call(request: APIRequestContext, who: Who, method: 'GET' | 'POST' | 'PUT' | 'DELETE', url: string, data?: unknown) {
  const res = await request.fetch(`${API}/${url}`, {
    method, data: data as object | undefined, timeout: SLOW,
    headers: { Accept: 'application/json', Authorization: `Bearer ${await tokenFor(request, who)}` },
  });
  const text = await res.text();
  let body: any = text;
  try { body = JSON.parse(text); } catch { /* not JSON */ }
  return { status: res.status(), body };
}

type Session = { page: Page; context: BrowserContext; errors: string[] };

/** A fresh browser context, signed in as `who` unless null, on `route`. */
async function open(browser: Browser, request: APIRequestContext, who: Who | null, route: string): Promise<Session> {
  const token = who ? await tokenFor(request, who) : null;
  const context = await browser.newContext({ baseURL: BASE, viewport: { width: 1440, height: 1200 }, colorScheme: 'light' });
  await context.addInitScript(([api, t]) => {
    window.localStorage.setItem('api_base', api!);
    if (t && !window.sessionStorage.getItem('seeded')) { window.localStorage.setItem('auth.token', t); window.sessionStorage.setItem('seeded', '1'); }
  }, [API, token] as const);
  const page = await context.newPage();
  const errors: string[] = [];
  page.on('requestfailed', (r) => { const why = r.failure()?.errorText ?? ''; if (r.url().startsWith(API) && !why.includes('ERR_ABORTED')) console.log(`requestfailed ${why} ${r.method()} ${r.url()}`); });
  page.on('pageerror', (e) => errors.push(`pageerror: ${e.message}`));
  page.on('response', (r) => { if (r.url().startsWith(API) && r.status() >= 500) errors.push(`${r.status()} ${r.url()}`); });
  await page.goto(route, { waitUntil: 'domcontentloaded' });
  return { page, context, errors };
}

/** The open page at 1440 and 390, light and dark; the window is put back. */
async function shots(page: Page, name: string) {
  for (const width of [1440, 390]) {
    for (const scheme of ['light', 'dark'] as const) {
      await page.setViewportSize({ width, height: width === 1440 ? 1200 : 1500 });
      await page.emulateMedia({ colorScheme: scheme });
      await page.waitForTimeout(900);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), `${name} ${width} scrolls sideways`).toBeLessThanOrEqual(0);
      await page.screenshot({ path: path.join(OUT, `real-${name}-${width}-${scheme}.png`) });
    }
  }
  await page.setViewportSize({ width: 1440, height: 1200 });
  await page.emulateMedia({ colorScheme: 'light' });
}

const button = (page: Page, name: string | RegExp) => page.getByRole('button', { name, exact: typeof name === 'string' });

async function choose(page: Page, label: string, option: string) {
  await button(page, new RegExp(`^${label}: `)).click();
  await button(page, option).last().click();
}

test.describe('phase 9 real API', () => {
  test.skip(!ENABLED, 'P9_E2E=1 turns on the real-API run');
  test.setTimeout(900_000);
  test.use({ actionTimeout: 90_000 });
  test.beforeAll(() => fs.mkdirSync(OUT, { recursive: true }));

  test('1. an officer signs in through the second step', async ({ browser, request }) => {
    const { page, context, errors } = await open(browser, request, null, '/login');
    await page.getByRole('textbox', { name: 'Email or phone' }).fill(PRESIDENT.id);
    await page.getByLabel('Password', { exact: true }).fill(PRESIDENT.pw);
    await button(page, 'Sign in').click();
    await expect(page).toHaveURL(/\/second-step$/);
    expect(await page.evaluate(() => window.localStorage.getItem('auth.token'))).toBeNull();
    await expect(page.getByLabel('6-digit code')).toBeVisible();
    await shots(page, 'second-step');
    await uiSignIn(page, PRESIDENT.id, PRESIDENT.pw);
    await expect(page).toHaveURL(/\/dashboard$/);
    expect(await page.evaluate(() => window.localStorage.getItem('auth.token'))).toBeTruthy();
    expect(errors).toEqual([]);
    await context.close();
  });

  test('2. the IT admin’s console Home and its queues', async ({ browser, request }) => {
    const overview = (await call(request, ADMIN, 'GET', 'admin/overview')).body;
    const { page, context, errors } = await open(browser, request, ADMIN, '/dashboard');
    await expect(page).toHaveURL(/\/admin$/);
    await expect(page.getByText('Waiting for you')).toBeVisible();
    if (overview.queues?.registrations) await expect(page.getByText(new RegExp(`^${overview.queues.registrations} registrations? (is|are) waiting$`))).toBeVisible();
    await expect(page.getByRole('link', { name: 'Audit log', exact: true })).toBeVisible();
    console.log(`queues ${JSON.stringify(overview.queues)}`);
    await shots(page, 'console');
    expect(errors).toEqual([]);
    await context.close();
  });

  test('3. the users list with a filter, and a person’s security panel', async ({ browser, request }) => {
    const { page, context, errors } = await open(browser, request, ADMIN, '/admin/users');
    await button(page, 'More filters').click();
    const answered = page.waitForResponse((r) => r.url().includes('/admin/users?') && r.url().includes('role=district_pastor'), { timeout: SLOW });
    await choose(page, 'Role', 'District Pastor');
    const list = await (await answered).json();
    expect(list.data.length).toBeGreaterThan(0);
    expect(list.data.every((u: any) => u.roles.includes('district_pastor'))).toBe(true);
    await expect(page.getByText(list.data[0].name, { exact: true }).first()).toBeVisible();
    await shots(page, 'users');

    await page.goto(`/admin/users/${list.data[0].id}`);
    await expect(page.getByText('Sign-in security')).toBeVisible();
    await expect(page.getByText('Signed-in devices')).toBeVisible();
    await shots(page, 'user-security');
    expect(errors).toEqual([]);
    await context.close();
  });

  test('4. the audit log and the system status', async ({ browser, request }) => {
    const { page, context, errors } = await open(browser, request, ADMIN, '/admin/audit');
    const audit = (await call(request, ADMIN, 'GET', 'admin/audit-logs')).body;
    expect(audit.data.length).toBeGreaterThan(0);
    await expect(page.getByRole('textbox', { name: 'IP address' })).toBeVisible();
    await expect(page.getByText('No entries match.')).toHaveCount(0);
    await expect(page.getByText('Signed in', { exact: false }).first()).toBeVisible();
    await shots(page, 'audit');

    await page.goto('/admin/status');
    await expect(page.getByText('backup:run')).toBeVisible();
    await expect(page.getByText(/^Database size: /)).toBeVisible();
    await shots(page, 'status');
    expect(errors).toEqual([]);
    await context.close();
  });

  test('5. a support issue is opened and resolved', async ({ browser, request }) => {
    const { page, context, errors } = await open(browser, request, ADMIN, '/admin/support/new');
    const title = `Real check ${Date.now()}`;
    await page.getByRole('textbox', { name: 'Title' }).fill(title);
    await page.getByRole('textbox', { name: 'Reported by (no account)' }).fill('Elder Kato');
    await button(page, 'Open the issue').click();
    await expect(page).toHaveURL(/\/admin\/support\/\d+/);
    const id = Number(/support\/(\d+)/.exec(page.url())![1]);
    await choose(page, 'State', 'Resolved');
    await page.getByRole('textbox', { name: 'Resolution' }).fill('Signed in again on the new phone.');
    await button(page, 'Save').click();
    await expect(page.getByText(/^Resolved .* by /)).toBeVisible();
    await shots(page, 'support-issue');
    const stored = (await call(request, ADMIN, 'GET', `admin/support-issues/${id}`)).body.issue;
    expect(stored).toMatchObject({ title, status: 'resolved', resolution: 'Signed in again on the new phone.', reporter: { name: 'Elder Kato' } });
    await page.goto('/admin/support');
    // The list opens on what is not resolved yet.
    await choose(page, 'State', 'All states');
    await expect(page.getByText(title).first()).toBeVisible();
    await shots(page, 'support');
    expect(errors).toEqual([]);
    await context.close();
  });

  test('6. the privacy notice with no sign-in', async ({ browser, request }) => {
    const notice = 'This is a test privacy notice for the scratch database.';
    const saved = await call(request, ADMIN, 'PUT', 'admin/settings', { values: { 'privacy.policy': { en: notice } } });
    expect(saved.status, JSON.stringify(saved.body)).toBe(200);
    const { page, context, errors } = await open(browser, request, null, '/login');
    await page.getByRole('link', { name: 'Privacy notice' }).click();
    await expect(page).toHaveURL(/\/privacy$/);
    await expect(page.getByText(notice)).toBeVisible();
    await shots(page, 'privacy');
    expect(errors).toEqual([]);
    await context.close();
  });

  test('7. technical access: ask, approve, the masked view, revoke', async ({ browser, request }) => {
    const index = (await call(request, ADMIN, 'GET', 'admin/report-index?form=district_monthly')).body.data as any[];
    const report = index.find((r) => r.status === 'submitted' && r.reference_no);
    expect(report, 'a sent district report').toBeTruthy();
    // Left over from an earlier run.
    for (const i of ((await call(request, ADMIN, 'GET', 'interventions?scope=mine&per_page=100')).body.data as any[])) {
      if (i.status === 'pending') await call(request, ADMIN, 'POST', `interventions/${i.id}/withdraw`);
      if (i.status === 'approved') await call(request, PRESIDENT, 'POST', `interventions/${i.id}/revoke`);
    }

    const [row] = sql(`select s.form_version_id, hex(s.answers), hex(v.definition) from submissions s join form_versions v on v.id = s.form_version_id where s.id = ${Number(report.id)}`);
    const [version, answersHex, definitionHex] = row!;
    const answers = JSON.parse(Buffer.from(answersHex!, 'hex').toString('utf8'));
    const definition = JSON.parse(Buffer.from(definitionHex!, 'hex').toString('utf8'));
    const section = definition.sections.find((s: any) => s.key === 'k');
    const column = section.columns[0].key as string;
    section.personal_data = 'giving';
    section.columns[0].member_name = true;
    const rows: Record<string, unknown>[] = Array.isArray(answers.k) && answers.k.length ? answers.k : [{}];
    rows[0] = { ...rows[0], [column]: NAME };
    const restore = () => sql(`update form_versions set definition = UNHEX('${definitionHex}') where id = ${version}; update submissions set answers = UNHEX('${answersHex}') where id = ${Number(report.id)}`);

    const admin = await open(browser, request, ADMIN, '/admin/interventions');
    let president: Session | null = null;
    try {
      sql(`update form_versions set definition = ${hex(JSON.stringify(definition))} where id = ${version}; update submissions set answers = ${hex(JSON.stringify({ ...answers, k: rows }))} where id = ${Number(report.id)}`);
      const { page } = admin;
      await page.getByRole('textbox', { name: 'Reference number' }).fill(report.reference_no);
      await button(page, 'Search').click();
      await button(page, `Ask for access to ${report.reference_no}`).click();
      await page.getByRole('dialog').getByRole('textbox', { name: 'Reason' }).fill('Real check: the paper layout of section K prints wrongly.');
      await page.getByRole('dialog').getByRole('button', { name: 'Send request', exact: true }).click();
      await expect(page.getByText('Request sent.')).toBeVisible();
      await shots(page, 'access-asked');
      const asked = ((await call(request, ADMIN, 'GET', 'interventions?scope=mine&status=pending')).body.data as any[])[0];

      president = await open(browser, request, PRESIDENT, `/access-requests?id=${asked.id}`);
      await button(president.page, 'Approve').first().click();
      await president.page.getByRole('dialog').getByRole('button', { name: 'Approve', exact: true }).click();
      await expect(president.page.getByRole('dialog')).toHaveCount(0);
      await expect(button(president.page, 'Revoke access').first()).toBeVisible();
      await shots(president.page, 'access-recipient');

      const answered = page.waitForResponse((r) => r.url().includes(`/interventions/${asked.id}/paper`), { timeout: SLOW });
      await page.goto(`/admin/interventions/${asked.id}`);
      const paper = await answered;
      expect(paper.status()).toBe(200);
      const text = await paper.text();
      expect(text, 'the server sends no name').not.toContain('Zebedee');
      expect(text).toContain('\\u2022\\u2022\\u2022');
      await expect(page.getByText('•••').first()).toBeAttached();
      await expect(page.getByText('Zebedee', { exact: false })).toHaveCount(0);
      await expect(page.getByTestId('time-left')).toBeVisible();
      await page.getByText('•••').first().scrollIntoViewIfNeeded();
      await shots(page, 'access-masked');

      await button(president.page, 'Revoke access').first().click();
      await president.page.getByRole('dialog').getByRole('button', { name: 'Revoke access', exact: true }).click();
      await expect(president.page.getByRole('dialog')).toHaveCount(0);
      // The open view asks about the grant twice a minute.
      await expect(page.getByText('Your access to this report has ended.')).toBeVisible();
      await expect(page.getByText('•••')).toHaveCount(0);
      await shots(page, 'access-ended');
      expect((await call(request, ADMIN, 'GET', `interventions/${asked.id}/paper`)).status).toBe(422);
      expect(admin.errors).toEqual([]);
      expect(president.errors).toEqual([]);
    } finally {
      restore();
      await president?.context.close();
      await admin.context.close();
    }
  });

  test('8. a pastor asks to delete their account, and is refused', async ({ browser, request }) => {
    await call(request, PASTOR, 'DELETE', 'me/deletion-request');
    const pastor = await open(browser, request, PASTOR, '/profile?tab=security');
    await expect(button(pastor.page, 'Ask to delete my account')).toBeVisible();
    // `php -S` answers one request at a time and the app gives a request 30 s: let the page finish loading first.
    await pastor.page.waitForLoadState('networkidle', { timeout: SLOW });
    await button(pastor.page, 'Ask to delete my account').click();
    const dialog = pastor.page.getByRole('dialog');
    await dialog.getByLabel('Password', { exact: true }).fill('not-the-password');
    await dialog.getByRole('textbox', { name: 'Why do you want it deleted?' }).fill('Real check: I am leaving the district.');
    const wrong = pastor.page.waitForResponse((r) => r.url().endsWith('/me/deletion-request') && r.request().method() === 'POST', { timeout: SLOW });
    await dialog.getByRole('button', { name: 'Send the request' }).click();
    expect((await (await wrong).json()).error.code).toBe('current_password_wrong');
    await dialog.getByLabel('Password', { exact: true }).fill(PASTOR.pw);
    await dialog.getByRole('button', { name: 'Send the request' }).click();
    await expect(pastor.page.getByText(/^You asked for your account to be deleted/)).toBeVisible();
    await pastor.page.getByText(/^You asked for your account to be deleted/).scrollIntoViewIfNeeded();
    await shots(pastor.page, 'deletion-asked');

    const admin = await open(browser, request, ADMIN, '/admin/deletion-requests');
    await button(admin.page, 'Refuse: Test Pastor').click();
    await admin.page.getByRole('dialog').getByRole('textbox', { name: 'Reason' }).fill('Hand over the church books first.');
    await shots(admin.page, 'deletion-queue');
    await admin.page.getByRole('dialog').getByRole('button', { name: 'Refuse', exact: true }).click();
    await expect(admin.page.getByText('Request refused.')).toBeVisible();

    await pastor.page.reload();
    await expect(pastor.page.getByText('The reason given: Hand over the church books first.')).toBeVisible();
    await pastor.page.getByText('The reason given:', { exact: false }).scrollIntoViewIfNeeded();
    await shots(pastor.page, 'deletion-refused');
    expect(pastor.errors).toEqual([]);
    expect(admin.errors).toEqual([]);
    await pastor.context.close();
    await admin.context.close();
  });

  test('9. an officer confirms an assistant and declines a delegation (L265.2)', async ({ browser, request }) => {
    const officer = (await call(request, PRESIDENT, 'GET', 'me')).body.user.id as number;
    const people = (await call(request, ADMIN, 'GET', 'admin/users?role=district_pastor&status=approved')).body.data as { id: number; name: string; email: string }[];
    const holder = people.find((p) => p.email !== PASTOR.id)!;
    const district = (await call(request, ADMIN, 'GET', 'directory/org')).body.zones[0].districts[0].id as number;
    const until = new Date(Date.now() + 60 * 86_400_000).toISOString().slice(0, 10);
    const seat = await call(request, ADMIN, 'POST', 'admin/assistants', { user_id: holder.id, officer_user_id: officer, permissions: ['reports.export'] });
    expect(seat.status, JSON.stringify(seat.body)).toBe(201);
    const delegation = await call(request, ADMIN, 'POST', 'admin/delegations', { user_id: holder.id, requested_by: officer, scope_type: 'district', scope_id: district, expires_on: until });
    expect(delegation.status, JSON.stringify(delegation.body)).toBe(201);
    try {
      // Staff, not Home: the single-process scratch API would keep the answer waiting behind the dashboard's figures.
      const { page, context, errors } = await open(browser, request, PRESIDENT, '/staff');
      await expect(page.getByText('Waiting for your confirmation')).toBeVisible();
      await expect(page.getByText(`${holder.name} as your officer assistant.`).first()).toBeVisible();
      await shots(page, 'confirmations-staff');
      const dialog = page.getByRole('dialog');
      for (const [choice, row, done] of [['Confirm', 'as your officer assistant.', 'Confirmed for'], ['Decline', 'to fill reports for', 'Declined for']] as const) {
        // The newest of its kind is the one asked for above.
        const item = page.getByText(`${holder.name} ${row}`, { exact: false }).first().locator('xpath=..');
        await item.getByRole('button', { name: choice, exact: true }).click();
        await dialog.getByRole('button', { name: choice, exact: true }).click();
        await expect(page.getByText(`${done} ${holder.name}.`)).toBeVisible();
        await expect(dialog).toHaveCount(0);
      }
      const rows = (await call(request, ADMIN, 'GET', 'admin/assistants')).body.data as { id: number; confirmation: string }[];
      expect(rows.find((r) => r.id === seat.body.assistant.id)?.confirmation).toBe('confirmed');
      const granted = (await call(request, ADMIN, 'GET', 'admin/delegations')).body.data as { id: number; confirmation: string }[];
      expect(granted.find((r) => r.id === delegation.body.delegation.id)?.confirmation).toBe('declined');
      expect(errors).toEqual([]);
      await context.close();
    } finally {
      await call(request, ADMIN, 'DELETE', `admin/assistants/${seat.body.assistant.id}`);
      await call(request, ADMIN, 'POST', `admin/delegations/${delegation.body.delegation.id}/revoke`);
    }
  });
});
