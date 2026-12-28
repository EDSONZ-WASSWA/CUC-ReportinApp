import fs from 'node:fs';
import path from 'node:path';
import type { APIRequestContext, Page } from '@playwright/test';

import { expect, test } from './fixtures';

/**
 * Phase 7 against a real API and a scratch database (no mocks). Skipped unless P7_E2E=1.
 *   P7_E2E=1 E2E_BASE_URL=http://127.0.0.1:8082 E2E_API_BASE_URL=http://127.0.0.1:8001/api/v1 \
 *     npx playwright test e2e/p7-real.spec.ts --project=desktop
 * The scratch database holds the demo seed (password demo123). The API must run with a router script (php -S ... public/index.php).
 * Output: design/p7/final (gitignored).
 */
const ENABLED = !!process.env.P7_E2E;
const API = process.env.E2E_API_BASE_URL ?? 'http://127.0.0.1:8001/api/v1';
const OUT = process.env.P7_REAL_DIR ?? path.resolve(__dirname, '../../design/p7/final');
const PASSWORD = 'demo123';

async function tokenFor(request: APIRequestContext, identifier: string): Promise<string> {
  const res = await request.post(`${API}/auth/login`, { data: { identifier, password: PASSWORD, device_name: 'p7-real' }, headers: { Accept: 'application/json' }, timeout: 300_000 });
  expect(res.status(), `sign-in ${identifier}`).toBe(200);
  return (await res.json()).token as string;
}

async function openAs(page: Page, request: APIRequestContext, identifier: string, route: string, scheme: 'light' | 'dark' = 'light', width = 1440, height = 1000) {
  const token = await tokenFor(request, identifier);
  await page.setViewportSize({ width, height });
  await page.emulateMedia({ colorScheme: scheme });
  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  await page.evaluate((t) => window.localStorage.setItem('auth.token', t), token);
  await page.goto(route, { waitUntil: 'domcontentloaded' });
  return token;
}

async function expectNoHScroll(page: Page, what: string) {
  const found = await page.evaluate(() => {
    const pageOver = Math.max(document.documentElement.scrollWidth - document.documentElement.clientWidth, document.body.scrollWidth - document.body.clientWidth);
    const boxes = Array.from(document.querySelectorAll('*')).filter((e) => {
      const s = getComputedStyle(e); return (s.overflowY === 'auto' || s.overflowY === 'scroll') && e.clientWidth > 0;
    });
    const box = boxes.map((e) => ({ over: e.scrollWidth - e.clientWidth, what: `${e.tagName} sw=${e.scrollWidth} cw=${e.clientWidth} ${(e.textContent ?? '').slice(0, 30)}` })).sort((a, b) => b.over - a.over)[0];
    return { pageOver, box };
  });
  expect(found.pageOver, `${what}: the page scrolls sideways`).toBeLessThanOrEqual(1);
  if (found.box) expect(found.box.over, `${what}: a scroll box overflows (${found.box.what})`).toBeLessThanOrEqual(3);
}

const SCREENS: { who: string; route: string; name: string; ready: RegExp }[] = [
  { who: 'youth@cuc.org', route: '/dashboard', name: 'f1-home-director', ready: /Adventurer investiture|Reports submitted|submitted/i },
  { who: 'ministerial@cuc.org', route: '/dashboard', name: 'f1-home-director-empty', ready: /No forms are set up/i },
  { who: 'youth@cuc.org', route: '/reports', name: 'f2-my-reports', ready: /\d+ \/ \d+ submitted/i },
  { who: 'president@cuc.org', route: '/union-reports', name: 'f3-4-union', ready: /Download PDF/i },
  { who: 'president@cuc.org', route: '/announcements', name: 'f5-announcements-president', ready: /Inbox/i },
  { who: 'youth@cuc.org', route: '/announcements', name: 'f5-announcements-director', ready: /Inbox/i },
];

test.describe('phase 7 real API', () => {
  test.skip(!ENABLED, 'P7_E2E=1 turns on the real-API run');
  test.describe.configure({ mode: 'serial' });
  test.use({ actionTimeout: 120_000 });

  test('screens of flows 1-5 at 1440 and 390, light and dark', async ({ page, request }) => {
    test.setTimeout(3_600_000);
    fs.mkdirSync(OUT, { recursive: true });
    for (const s of SCREENS) {
      if (process.env.P7_ONLY && !s.name.includes(process.env.P7_ONLY)) continue;
      for (const [w, h] of [[1440, 2200], [390, 2600]] as const) {
        for (const scheme of ['light', 'dark'] as const) {
          await openAs(page, request, s.who, s.route, scheme, w, h);
          await expect(page.getByText(s.ready).first()).toBeVisible({ timeout: 240_000 });
          await page.waitForTimeout(1500);
          if (w === 390) await expectNoHScroll(page, `${s.name} ${w} ${scheme}`);
          await page.screenshot({ path: path.join(OUT, `${s.name}_${w}_${scheme}.png`), fullPage: true });
        }
      }
    }
  });

  test('flows 7 and 8: pastor reminders, status filter, no extra dashboard call, settings, notification gone', async ({ page, request }) => {
    test.setTimeout(1_200_000);
    const facts: Record<string, unknown> = {};
    // 7: pastor Home reminders
    const dash: string[] = [];
    page.on('request', (r) => { if (/\/dashboard(\?|$)/.test(r.url())) dash.push(r.url()); });
    await openAs(page, request, 'pastor@cuc.org', '/dashboard');
    const seeAll = page.getByText(/^See all \(\d+\)$/).first();
    await expect(seeAll).toBeVisible({ timeout: 240_000 });
    facts.seeAll = await seeAll.textContent();
    facts.reminderButtons = await page.getByText(/Fill|Continue|Start/).count();
    await page.waitForTimeout(500);
    await page.screenshot({ path: path.join(OUT, 'f7-home-pastor_1440_light.png'), fullPage: true });
    await seeAll.click();
    await page.waitForURL(/\/forms/, { timeout: 60_000 });
    facts.afterSeeAllUrl = page.url();
    // 8: no extra GET /dashboard off Home
    dash.length = 0;
    await page.goto('/reports', { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(15_000);
    facts.dashboardCallsOnReports = dash.length;
    // 8: Draft filter for pastor vs director vs president
    for (const who of ['pastor@cuc.org', 'youth@cuc.org', 'president@cuc.org']) {
      await openAs(page, request, who, '/reports');
      await page.waitForTimeout(20_000);
      const statusField = page.getByText('Status', { exact: true }).first();
      await statusField.click({ trial: false }).catch(() => {});
      await page.waitForTimeout(500);
      facts[`draftOption_${who}`] = await page.getByText(/^Draft$/).count();
      await page.keyboard.press('Escape');
    }
    // 8: settings has no Exports group
    await openAs(page, request, 'admin@cuc.org', '/admin/settings');
    await page.waitForTimeout(20_000);
    facts.settingsExports = await page.getByText(/^Exports?$/i).count();
    fs.writeFileSync(path.join(OUT, '..', 'facts-7-8.json'), JSON.stringify(facts, null, 2));
    console.log('FACTS78 ' + JSON.stringify(facts));
  });

  test('flow 8: the Draft status filter is for people who fill, and a notification for a hidden announcement shows the gone text', async ({ page, request }) => {
    test.setTimeout(900_000);
    const facts: Record<string, unknown> = {};
    // The pastor's Reports screen is the district view and has no status filter at all (drafts are in My Forms).
    for (const who of ['youth@cuc.org', 'president@cuc.org']) {
      await openAs(page, request, who, '/reports');
      const all = page.getByText('All statuses').first();
      await expect(all).toBeVisible({ timeout: 240_000 });
      await all.click();
      await page.waitForTimeout(3000);
      await page.screenshot({ path: path.join(OUT, `f8-status-menu-${who.split('@')[0]}_1440_light.png`) });
      facts[`draft_${who}`] = await page.getByText(/^Draft$/).count();
      facts[`options_${who}`] = await page.getByRole('option').allTextContents();
      await page.keyboard.press('Escape');
    }
    // The hidden announcement id from the API: the pastor's own notification is never created, so open the route directly.
    await openAs(page, request, 'pastor@cuc.org', '/announcements?id=4');
    await page.getByText('This announcement is no longer available.').first().waitFor({ timeout: 240_000 }).catch(() => {});
    facts.goneText = await page.getByText('This announcement is no longer available.').count();
    await page.screenshot({ path: path.join(OUT, 'f8-announcement-gone_1440_light.png') });
    console.log('FACTS8 ' + JSON.stringify(facts));
  });

  test('flow 9a: offline start as the pastor keeps the last saved data, and coming back online refreshes /me', async ({ page, request }) => {
    test.setTimeout(900_000);
    const facts: Record<string, unknown> = {};
    // The first draft of the pastor's own list (id taken from GET /my/forms).
    const tok = await tokenFor(request, 'pastor@cuc.org');
    const mine = await (await request.get(`${API}/my/forms`, { headers: { Authorization: `Bearer ${tok}`, Accept: 'application/json' }, timeout: 300_000 })).json();
    const draftId = (mine.data ?? mine).find((i: { submission_id: number | null }) => i.submission_id)?.submission_id as number;
    facts.draftId = draftId;
    await openAs(page, request, 'pastor@cuc.org', `/forms/${draftId}`);
    await expect(page.getByText(/Save|Saved|Send|Submit/i).first()).toBeVisible({ timeout: 240_000 });
    await page.waitForTimeout(5000);
    await page.screenshot({ path: path.join(OUT, 'f9a-draft-online-pastor_1440_light.png') });
    const meCalls: string[] = [];
    page.on('request', (r) => { if (/\/me(\?|$)/.test(r.url())) meCalls.push(r.url()); });
    await page.route('**/api/v1/**', (route) => route.abort('connectionrefused'));
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(8000);
    facts.offlineBanner = await page.getByText('You are offline — showing the last saved data.').count();
    facts.offlineStillSignedIn = !/\/login/.test(page.url());
    facts.offlineDraftSeen = await page.getByText(/Save|Saved|Send|Submit/i).count();
    await page.screenshot({ path: path.join(OUT, 'f9a-offline-start-pastor_1440_light.png'), fullPage: true });
    await page.unroute('**/api/v1/**');
    meCalls.length = 0;
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(40_000);
    facts.meCallsAfterBackOnline = meCalls.length;
    facts.bannerAfterOnline = await page.getByText('You are offline — showing the last saved data.').count();
    console.log('FACTS9A ' + JSON.stringify(facts));
  });

  test('flow 9b: a queued change, sign-out, another person on the same device, then the first person again', async ({ page, request }) => {
    test.setTimeout(1_200_000);
    const facts: Record<string, unknown> = {};
    const DRAFT = 266;
    const tokP = await tokenFor(request, 'pastor@cuc.org');
    const before = await (await request.get(`${API}/submissions/${DRAFT}`, { headers: { Authorization: `Bearer ${tokP}`, Accept: 'application/json' }, timeout: 300_000 })).json();
    const versionBefore = (before.data ?? before).version ?? null;
    await openAs(page, request, 'pastor@cuc.org', `/forms/${DRAFT}`);
    const field = page.locator('input:not([type=hidden]):not([readonly]):not([disabled]):not([placeholder^="Search"])').first();
    await expect(field).toBeVisible({ timeout: 240_000 });
    await page.waitForTimeout(4000);
    await page.route('**/api/v1/**', (route) => route.abort('connectionrefused'));
    await field.focus();
    await page.waitForTimeout(300);
    await field.fill('7777');
    await field.blur();
    await page.waitForTimeout(6000);
    facts.queuedBanner = await page.getByText(/Offline — \d+ changes? waiting/).count();
    await page.screenshot({ path: path.join(OUT, 'f9b-1-queued-pastor_1440_light.png') });
    // Sign out: the warning names the unsent change.
    await page.getByRole('button', { name: 'Account menu' }).first().click();
    await page.getByText('Sign out', { exact: true }).first().click();
    await page.waitForTimeout(1500);
    facts.signOutWarning = await page.getByText(/change not sent yet|changes not sent yet/).count();
    await page.screenshot({ path: path.join(OUT, 'f9b-2-signout-warning_1440_light.png') });
    await page.getByRole('button', { name: /^Sign out$/ }).last().click();
    await page.waitForURL(/\/login/, { timeout: 60_000 });
    await page.unroute('**/api/v1/**');
    // The associate signs in with the API up.
    await page.waitForTimeout(1500);
    facts.signInNamesPastor = await page.getByText(/Unsent changes from .* are waiting on this device/).count();
    await page.screenshot({ path: path.join(OUT, 'f9b-3-login-names-unsent_1440_light.png') });
    const meCalls: string[] = [];
    const posts: string[] = [];
    page.on('request', (r) => { if (['POST', 'PUT', 'PATCH'].includes(r.method()) && /\/(submissions|my)\//.test(r.url())) posts.push(`${r.method()} ${r.url()}`); });
    await page.getByLabel(/Email or phone/i).fill('associate@cuc.org');
    await page.getByLabel(/^Password/i).fill(PASSWORD);
    await page.getByRole('button', { name: /^Sign in$/ }).click();
    await page.waitForURL(/\/dashboard|\/forms/, { timeout: 240_000 });
    await page.waitForTimeout(40_000);
    facts.writesWhileAssociate = posts.slice();
    await page.screenshot({ path: path.join(OUT, 'f9b-4-associate-home_1440_light.png') });
    void meCalls;
    const tokA = await tokenFor(request, 'associate@cuc.org');
    const mid = await (await request.get(`${API}/submissions/${DRAFT}`, { headers: { Authorization: `Bearer ${tokA}`, Accept: 'application/json' }, timeout: 300_000 })).json();
    facts.draftVersionBefore = versionBefore;
    facts.draftVersionWhileAssociate = (mid.data ?? mid).version ?? null;
    facts.associateSeesPastorQueued = await page.getByText(/Offline — \d+ changes? waiting/).count();
    // The associate signs out and the pastor signs in again: the queued change is sent under the pastor.
    await page.getByRole('button', { name: 'Account menu' }).first().click();
    await page.getByText('Sign out', { exact: true }).first().click();
    await page.waitForTimeout(1500);
    if (await page.getByText('Sign out?').count()) await page.getByRole('button', { name: /^Sign out$/ }).last().click();
    await page.waitForURL(/\/login/, { timeout: 60_000 });
    posts.length = 0;
    await page.getByLabel(/Email or phone/i).fill('pastor@cuc.org');
    await page.getByLabel(/^Password/i).fill(PASSWORD);
    await page.getByRole('button', { name: /^Sign in$/ }).click();
    await page.waitForURL(/\/dashboard|\/forms/, { timeout: 240_000 });
    await page.waitForTimeout(60_000);
    facts.writesAfterPastorSignsIn = posts.slice();
    const after = await (await request.get(`${API}/submissions/${DRAFT}`, { headers: { Authorization: `Bearer ${tokP}`, Accept: 'application/json' }, timeout: 300_000 })).json();
    facts.draftHas7777 = JSON.stringify(after).includes('7777');
    console.log('FACTS9B ' + JSON.stringify(facts));
  });

  test('flow 9c: a deactivated account signs out on its next request and its local data is wiped', async ({ page, request }) => {
    test.setTimeout(900_000);
    const facts: Record<string, unknown> = {};
    const adminTok = await tokenFor(request, 'admin@cuc.org');
    const H = { Authorization: `Bearer ${adminTok}`, Accept: 'application/json', 'Content-Type': 'application/json' };
    const found = await (await request.get(`${API}/admin/users?search=ministerial%40cuc.org`, { headers: H, timeout: 300_000 })).json();
    const rows = (found.data ?? found.users ?? found) as { id: number; email: string }[];
    const uid = rows.find((u) => u.email === 'ministerial@cuc.org')!.id;
    await openAs(page, request, 'ministerial@cuc.org', '/dashboard');
    await expect(page.getByText(/No forms are set up/i)).toBeVisible({ timeout: 240_000 });
    await page.waitForTimeout(3000);
    const keysOf = () => page.evaluate(() => Object.keys(window.localStorage).filter((k) => k !== 'api_base').length + ' keys, db: ' + ((indexedDB as any).databases ? 'n/a' : 'n/a'));
    facts.localBefore = await keysOf();
    facts.tokenBefore = await page.evaluate(() => !!window.localStorage.getItem('auth.token'));
    const d = await request.post(`${API}/admin/users/${uid}/deactivate`, { headers: H, data: {}, timeout: 300_000 });
    facts.deactivateStatus = d.status();
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.waitForURL(/\/login/, { timeout: 240_000 });
    await page.waitForTimeout(2000);
    facts.closedMessage = await page.getByText('This account is no longer active.').count();
    facts.tokenAfter = await page.evaluate(() => !!window.localStorage.getItem('auth.token'));
    facts.localAfter = await keysOf();
    facts.idbAfter = await page.evaluate(async () => ((indexedDB as any).databases ? (await (indexedDB as any).databases()).length : -1));
    await page.screenshot({ path: path.join(OUT, 'f9c-deactivated-login_1440_light.png') });
    // Put the account back (scratch DB).
    const r = await request.post(`${API}/admin/users/${uid}/reactivate`, { headers: H, data: {}, timeout: 300_000 });
    facts.reactivateStatus = r.status();
    console.log('FACTS9C ' + JSON.stringify(facts));
  });

  // ---- Round 2 (L210-L218): the shots carry an -r2 suffix. ----
  const R2: { who: string; route: string; name: string; ready: RegExp; sizes: [number, number][] }[] = [
    { who: 'youth@cuc.org', route: '/dashboard', name: 'r2-home-director-by-form', ready: /Youth Ministries Quarterly Report/i, sizes: [[1440, 2400], [390, 2800]] },
    { who: 'president@cuc.org', route: '/union-reports?form=youth_q&period=68&zone=2', name: 'r2-zone-summary', ready: /Download PDF/i, sizes: [[1440, 2200], [390, 2800]] },
  ];
  test('round 2 shots: Home by-form bars and the zone summary, 1440 and 390, light and dark', async ({ page, request }) => {
    test.setTimeout(3_600_000);
    fs.mkdirSync(OUT, { recursive: true });
    for (const s of R2) for (const [w, h] of s.sizes) for (const scheme of ['light', 'dark'] as const) {
      await openAs(page, request, s.who, s.route, scheme, w, h);
      await expect(page.getByText(s.ready).first()).toBeVisible({ timeout: 240_000 });
      await page.waitForTimeout(2500);
      if (w === 390) await expectNoHScroll(page, `${s.name} ${w} ${scheme}`);
      await page.screenshot({ path: path.join(OUT, `${s.name}_${w}_${scheme}-r2.png`), fullPage: true });
    }
  });

  test('round 2: Settings with the reporting start date set (and cleared again)', async ({ page, request }) => {
    test.setTimeout(1_800_000);
    const tok = await tokenFor(request, 'admin@cuc.org');
    const H = { Authorization: `Bearer ${tok}`, Accept: 'application/json', 'Content-Type': 'application/json' };
    const put = (v: string | null) => request.put(`${API}/admin/settings`, { headers: H, data: { values: { 'reporting.starts_on': v } }, timeout: 300_000 });
    try {
      expect((await put('2026-11-01')).status()).toBe(200);
      for (const [w, h] of [[1440, 1800], [390, 2600]] as const) for (const scheme of ['light', 'dark'] as const) {
        await openAs(page, request, 'admin@cuc.org', '/admin/settings', scheme, w, h);
        await expect(page.getByText('Calendar', { exact: true }).first()).toBeVisible({ timeout: 240_000 });
        await page.getByText('Calendar', { exact: true }).first().click();
        await expect(page.getByText('Reporting starts on').first()).toBeVisible({ timeout: 240_000 });
        await page.getByText('Reporting starts on').first().scrollIntoViewIfNeeded();
        await page.waitForTimeout(1500);
        if (w === 390) await expectNoHScroll(page, `settings ${w} ${scheme}`);
        await page.screenshot({ path: path.join(OUT, `r2-settings-start-date_${w}_${scheme}-r2.png`), fullPage: true });
      }
    } finally {
      expect((await put(null)).status()).toBe(200);
    }
  });

  test('round 2 check 6: the Draft status filter, as seen in the status menu', async ({ page, request }) => {
    test.setTimeout(900_000);
    const facts: Record<string, unknown> = {};
    for (const who of ['youth@cuc.org', 'president@cuc.org']) {
      await openAs(page, request, who, '/reports', 'light', 1440, 1500);
      const all = page.getByText('All statuses').first();
      await expect(all).toBeVisible({ timeout: 240_000 });
      await page.waitForTimeout(8000);
      await all.click();
      await page.waitForTimeout(3000);
      facts[`${who}_menuTexts`] = await page.evaluate(() => ['All statuses', 'Submitted', 'On time', 'Late', 'Missing', 'Returned', 'Draft'].filter((x) => Array.from(document.querySelectorAll('*')).some((e) => e.children.length === 0 && (e.textContent ?? '').trim() === x && (e as HTMLElement).offsetParent !== null && e.getBoundingClientRect().top > 700)));
      await page.screenshot({ path: path.join(OUT, `r2-status-menu-${who.split('@')[0]}_1440_light-r2.png`) });
      await page.keyboard.press('Escape');
    }
    const t = await tokenFor(request, 'pastor@cuc.org');
    facts.pastorHasStatusFilter = (await request.get(`${API}/me`, { headers: { Authorization: `Bearer ${t}`, Accept: 'application/json' }, timeout: 300_000 })).status();
    console.log('FACTS6 ' + JSON.stringify(facts));
  });

  test('round 2 check 7: two tabs sign out together, and an unopened report screen offline is not blank', async ({ browser, request }) => {
    test.setTimeout(1_200_000);
    const facts: Record<string, unknown> = {};
    const token = await tokenFor(request, 'pastor@cuc.org');
    const context = await browser.newContext({ baseURL: process.env.E2E_BASE_URL });
    await context.addInitScript((base) => { try { window.localStorage.setItem('api_base', base); } catch { /* ignore */ } }, API);
    const tab1 = await context.newPage();
    await tab1.goto('/login', { waitUntil: 'domcontentloaded' });
    await tab1.evaluate((x) => window.localStorage.setItem('auth.token', x), token);
    await tab1.goto('/forms', { waitUntil: 'domcontentloaded' });
    await expect(tab1.getByText('My Forms').first()).toBeVisible({ timeout: 240_000 });
    const tab2 = await context.newPage();
    await tab2.goto('/forms', { waitUntil: 'domcontentloaded' });
    await expect(tab2.getByText('My Forms').first()).toBeVisible({ timeout: 240_000 });
    await tab2.getByRole('button', { name: 'Account menu' }).first().click();
    await tab2.getByText('Sign out', { exact: true }).first().click();
    await tab2.waitForTimeout(1500);
    if (await tab2.getByText('Sign out?').count()) await tab2.getByRole('button', { name: /^Sign out$/ }).last().click();
    await tab2.waitForURL(/\/login/, { timeout: 60_000 });
    await tab1.waitForURL(/\/login/, { timeout: 30_000 }).then(() => { facts.tab1WentToSignIn = true; }).catch(() => { facts.tab1WentToSignIn = false; });
    facts.tab1Url = tab1.url();
    await tab1.screenshot({ path: path.join(OUT, 'r2-tab1-after-signout-in-tab2_1440_light-r2.png') });
    // Offline: sign in again, open My Forms, go offline, open a report screen not opened in this tab.
    const token2 = await tokenFor(request, 'pastor@cuc.org');
    await tab1.evaluate((x) => window.localStorage.setItem('auth.token', x), token2);
    await tab1.goto('/forms', { waitUntil: 'domcontentloaded' });
    await expect(tab1.getByText('My Forms').first()).toBeVisible({ timeout: 240_000 });
    await tab1.waitForTimeout(8000);
    const mine = await (await request.get(`${API}/my/forms`, { headers: { Authorization: `Bearer ${token2}`, Accept: 'application/json' }, timeout: 300_000 })).json();
    const other = ((mine.data ?? mine) as { submission_id: number | null }[]).map((i) => i.submission_id).filter(Boolean).find((id) => id !== 266 && id !== 149) as number;
    facts.unopenedReportId = other;
    await context.setOffline(true);
    // Open the report from the Continue card on the My Forms list (a real in-app navigation), offline.
    await tab1.getByText('Continue', { exact: true }).first().click({ timeout: 60_000 }).catch(() => { facts.clickFailed = true; });
    await tab1.waitForTimeout(20_000);
    facts.offlineUrl = tab1.url();
    const body = (await tab1.locator('body').innerText()).trim();
    facts.offlineBodyLength = body.length;
    facts.offlineBodyStart = body.replace(/\s+/g, ' ').slice(0, 220);
    await tab1.screenshot({ path: path.join(OUT, 'r2-offline-unopened-report_1440_light-r2.png') });
    await context.setOffline(false);
    await context.close();
    console.log('FACTS7 ' + JSON.stringify(facts));
  });

  test('round 2 check 8: a taken display name is refused under the field (no publish, draft discarded)', async ({ page, request }) => {
    test.setTimeout(900_000);
    const facts: Record<string, unknown> = {};
    await openAs(page, request, 'admin@cuc.org', '/admin/forms/youth_m', 'light', 1440, 1400);
    const field = page.getByText('Display name', { exact: true }).first().locator('xpath=following::*[self::input or self::textarea][1]');
    await expect(field).toBeVisible({ timeout: 240_000 });
    await field.fill('Youth Ministries Quarterly Report');
    await field.blur();
    await page.getByText('Save draft', { exact: true }).first().click();
    await page.waitForTimeout(15_000);
    facts.messageShown = await page.getByText('Another form already lists under this name. Choose another.').count();
    await page.screenshot({ path: path.join(OUT, 'r2-builder-name-refused_1440_light-r2.png') });
    const tok = await tokenFor(request, 'admin@cuc.org');
    const H = { Authorization: `Bearer ${tok}`, Accept: 'application/json', 'Content-Type': 'application/json' };
    const detail = await (await request.get(`${API}/design/forms/youth_m`, { headers: H, timeout: 300_000 })).json();
    facts.serverDraftAfterRefusal = (detail.draft ?? detail.form?.draft ?? null) !== null;
    facts.published = JSON.stringify(detail).includes('"published"');
    console.log('FACTS8 ' + JSON.stringify(facts));
  });
});
