import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { API as P6_API, fillSubmission, mockP6 } from './p6-mocks';
import { mockP7 } from './p7-mocks';

/**
 * Phase 7 screenshots with a mocked API (no backend). Skipped in the default e2e run.
 *   P7_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8177 npx playwright test e2e/p7-shots.spec.ts --project=desktop
 * Serve an `npx expo export --platform web` build at E2E_BASE_URL. Output: P7_SHOTS_DIR (default design/p7, gitignored).
 */
const ENABLED = !!process.env.P7_SHOTS;
const OUT = process.env.P7_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p7');
const SIZES = [{ size: '1440', width: 1440, tall: 2000 }, { size: '390', width: 390, tall: 3400 }];
const SCHEMES = ['light', 'dark'] as const;

const press = (page: Page, name: string) => page.getByRole('radio', { name, exact: true }).click();

/** The open screen at both widths and schemes, without loading it again (it may be offline). */
async function shootAll(page: Page, name: string) {
  for (const { size, width } of SIZES) {
    for (const colorScheme of SCHEMES) {
      await page.setViewportSize({ width, height: 900 });
      await page.emulateMedia({ colorScheme });
      await page.waitForTimeout(800); // the screen's fade-in
      await page.screenshot({ path: path.join(OUT, `${name}_${size}_${colorScheme}.png`) });
    }
  }
  await page.setViewportSize({ width: 1440, height: 900 });
}

/** L208: an old report, not in My Forms, sent by someone else while this device held changes to it. */
const SENT = {
  ...fillSubmission, id: 990, form: { key: 'church_monthly', title: 'Church monthly report' }, period: { id: 2, label: 'June 2025', due_on: '2025-07-05' },
  status: 'submitted', display_status: 'submitted', completeness_pct: 100, can: { edit: false, request_edit: true }, edit_request: null,
  sent: { by: { id: 5, name: 'Amy Associate' }, at: '2025-07-03T10:00:00Z' },
};

/** L207.3: a pastor with one report waiting to send and one the server refused (the PUTs never get through). */
async function mockQueued(page: Page, who: 'pastor' | 'station' = 'pastor') {
  await mockP6(page, who);
  await page.context().addInitScript(() => {
    const batch = JSON.stringify([{ paths: ['a.a1'], values: { 'a.a1': 5 }, base_version: 1, queued_at: '2026-12-27T09:00:00Z' }]);
    window.localStorage.setItem('offline:u1:queue:916', batch);
    window.localStorage.setItem('offline:u1:queue:913', batch);
    window.localStorage.setItem('offline:u1:refused:913', 'true');
  });
  // Seeded once, so a discard is not undone by the next page load.
  await page.context().addInitScript((sent) => {
    if (window.sessionStorage.getItem('seeded')) return;
    window.sessionStorage.setItem('seeded', '1');
    window.localStorage.setItem('offline:u1:queue:990', JSON.stringify([{ paths: ['churches.church_1.members', 'churches.church_2.tithe'], values: { 'churches.church_1.members': 391, 'churches.church_2.tithe': 9800000 }, base_version: 5, queued_at: '2025-07-02T09:00:00Z' }]));
    window.localStorage.setItem('offline:u1:refused:990', 'true');
    window.localStorage.setItem('offline:u1:sub:990', JSON.stringify({ submission: sent }));
  }, SENT);
  await page.route(`${P6_API}/submissions/**`, (route) => (route.request().method() === 'PUT' ? route.abort() : route.fallback()));
  const cors = { 'access-control-allow-origin': '*' };
  await page.route(`${P6_API}/submissions/990`, (route) => (route.request().method() === 'GET'
    ? route.fulfill({ headers: cors, contentType: 'application/json', body: JSON.stringify({ submission: SENT }) })
    : route.fallback()));
}

const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true }).last();

const signOut = async (page: Page) => {
  await page.getByRole('button', { name: 'Sign out' }).last().click();
};

const SHOTS: { name: string; route: string; queued?: boolean; gone?: boolean; who?: 'station'; emptyHome?: boolean; act?: (page: Page, width: number) => Promise<void> }[] = [
  { name: 'department-home', route: '/dashboard' },
  { name: 'department-home-empty', route: '/dashboard', emptyHome: true },
  { name: 'request-preset', route: '/requests/forms/new?kind=change&form=youth_q' },
  { name: 'announcements-open', route: '/announcements?id=9' },
  { name: 'my-reports', route: '/reports' },
  // At 1440 a report opens beside the tree; at 390 the same tap opens the report page, so only the wide one is taken.
  { name: 'my-reports-panel', route: '/reports', act: async (page, width) => { if (width >= 1200) await page.getByRole('button', { name: /Youth Ministries Quarterly Report Q4 2026: Submitted$/ }).first().click(); } },
  // L213.5: the whole option list shows, at both widths.
  { name: 'my-reports-status', route: '/reports', act: async (page) => { await page.getByRole('button', { name: 'Status: All statuses' }).click(); await page.getByRole('button', { name: 'Not submitted', exact: true }).waitFor(); } },
  { name: 'zone-summary', route: '/union-reports?form=youth_q&period=4&zone=1' },
  { name: 'union-report', route: '/union-reports' },
  { name: 'announcements-inbox', route: '/announcements' },
  { name: 'announcements-compose', route: '/announcements?tab=new', act: async (page) => { await press(page, 'Pastors'); } },
  { name: 'announcements-sent', route: '/announcements?tab=sent' },
  { name: 'waiting-home', route: '/dashboard', queued: true },
  { name: 'waiting-home-zone', route: '/dashboard', queued: true, who: 'station' },
  { name: 'waiting-my-forms', route: '/forms', queued: true },
  { name: 'attention', route: '/forms/990', queued: true },
  { name: 'attention-ask', route: '/forms/990', queued: true, act: async (page) => { await button(page, 'Ask to edit').click(); } },
  { name: 'attention-discard', route: '/forms/990', queued: true, act: async (page) => { await button(page, 'Discard these changes').click(); } },
  // L210.6: the report can no longer be opened; the panel comes from the cached copy.
  { name: 'attention-gone', route: '/forms/990', queued: true, gone: true },
  { name: 'signout-question', route: '/profile', queued: true, act: signOut },
  { name: 'signin-note', route: '/profile', queued: true, act: async (page) => {
    await signOut(page);
    await page.waitForTimeout(1000);
    await signOut(page);
  } },
];

test.describe('p7 screenshots', () => {
  test.skip(!ENABLED, 'set P7_SHOTS=1');
  test.setTimeout(600_000);
  test('L208: Ask to edit names the changed fields; discard clears only that report', async ({ page }) => {
    await mockQueued(page);
    let reason = '';
    await page.route(`${P6_API}/submissions/990/edit-requests`, (route) => {
      if (route.request().method() === 'POST') reason = (route.request().postDataJSON() as { reason: string }).reason;
      return route.fallback();
    });
    await page.goto('/forms/990');
    // The "Not sent" group names it from the cached copy.
    await page.goto('/forms');
    await expect(page.getByRole('button', { name: /Church monthly report June 2025: Needs your attention/ })).toBeVisible();
    await page.goto('/dashboard');
    await expect(page.getByRole('button', { name: /Church monthly report June 2025: Needs your attention/ })).toBeVisible();
    await page.goto('/forms/990');
    await button(page, 'Ask to edit').click();
    await button(page, 'Send request').click();
    await expect.poll(() => reason).toContain('Members');
    expect(reason).toContain('Tithe received');
    await button(page, 'Discard these changes').click();
    await expect(page.getByText('2 unsent changes will be deleted')).toBeVisible();
    await button(page, 'Discard these changes').click();
    await expect(page.getByText('Your change:', { exact: false })).toHaveCount(0);
    const queues = await page.evaluate(() => Object.keys(window.localStorage).filter((k) => k.startsWith('offline:u1:queue:')).sort());
    expect(queues).toEqual(['offline:u1:queue:913', 'offline:u1:queue:916']);
  });
  // L216.6, L217.2: with no connection a report screen never opened in this tab has its script already, and shows the
  // stored copy instead of a blank page or a skeleton.
  test('L217: a report screen not yet opened in the tab opens offline', async ({ page, context }) => {
    await mockQueued(page);
    const scripts: string[] = [];
    page.on('request', (r) => { if (r.url().includes('/_expo/')) scripts.push(decodeURIComponent(r.url())); });
    await page.goto('/forms');
    const row = page.getByRole('button', { name: /Church monthly report June 2025: Needs your attention/ });
    await expect(row).toBeVisible();
    await expect.poll(() => scripts.filter((u) => /\/(preview|\[id\])-/.test(u)).length).toBeGreaterThanOrEqual(2);
    await page.waitForLoadState('networkidle');
    await page.route(`${P6_API}/**`, (route) => route.abort('internetdisconnected'));
    await context.setOffline(true);
    await row.click();
    await expect(page.getByRole('button', { name: 'Discard these changes' })).toBeVisible({ timeout: 20_000 });
  });
  // L219: the drafts due next are stored while online; offline they open, keep what is typed and can be previewed,
  // and a report that was never stored says so instead of a blank screen.
  test('L219: a draft never opened fills and previews offline; one not stored says why', async ({ page, context }) => {
    await mockP6(page, 'pastor');
    await page.route(`${P6_API}/submissions/913`, (route) => (route.request().method() === 'GET'
      ? route.fulfill({ headers: { 'access-control-allow-origin': '*' }, contentType: 'application/json', body: JSON.stringify({ submission: { ...fillSubmission, id: 913 } }) })
      : route.fallback()));
    await page.goto('/forms');
    const stored = () => page.evaluate(() => Object.keys(window.localStorage).filter((k) => /^offline:u1:sub:(907|913|916)$/.test(k)).length);
    await expect.poll(stored).toBe(3);
    // L217.2: the screens' scripts are fetched 1.5 seconds after the shell opens.
    await page.waitForTimeout(3000);
    await page.waitForLoadState('networkidle');
    await page.evaluate(() => window.localStorage.removeItem('offline:u1:sub:916'));
    await page.route(`${P6_API}/**`, (route) => route.abort('internetdisconnected'));
    await context.setOffline(true);
    // "Next to finish" is the youth monthly draft (913), never opened in this tab.
    await page.getByRole('button', { name: 'Continue' }).first().click();
    await expect(page.getByRole('button', { name: 'Preview & submit' })).toBeVisible({ timeout: 20_000 });
    await page.getByRole('textbox', { name: 'Members' }).first().fill('7');
    await page.keyboard.press('Tab');
    await expect.poll(() => page.evaluate(() => window.localStorage.getItem('offline:u1:queue:913') ?? '')).toContain('7');
    await page.getByRole('button', { name: 'Preview & submit' }).click();
    await expect(page.getByText('Checking and sending need a connection.', { exact: false })).toBeVisible({ timeout: 20_000 });
    await shootAll(page, 'offline-preview');
    await page.goBack();
    await page.goBack();
    await page.getByRole('button', { name: 'Officers: 2 to send' }).click();
    await page.getByRole('button', { name: 'Continue' }).last().click();
    await expect(page.getByText('This report is not saved on this device yet. Connect once to open it.')).toBeVisible({ timeout: 20_000 });
    await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible();
    await shootAll(page, 'offline-not-stored');
  });
  // L220.1, L235.4: offline, a list with no stored copy says so; online, an unreachable server says it is not answering.
  test('L220: a list page with no stored copy says so offline', async ({ page, context }) => {
    await mockP6(page, 'pastor');
    const message = page.getByText('This page is not saved on this device yet. Connect once to open it.');
    await page.goto('/notifications');
    await expect(page.getByRole('button', { name: 'Try again' })).toHaveCount(0);
    await page.waitForLoadState('networkidle');
    await context.setOffline(true);
    // The unread list was never read: TanStack holds it, with no error to show.
    await page.getByRole('button', { name: /^Showing all/ }).click();
    await expect(message).toBeVisible({ timeout: 20_000 });
    await shootAll(page, 'offline-list-not-stored');
    await context.setOffline(false);
    await page.route(`${P6_API}/churches**`, (route) => route.abort('internetdisconnected'));
    await page.goto('/churches');
    // L235.4: the browser is online here, so it is the server that is not answering, not a missing copy.
    await expect(page.getByText('The server is unavailable. Try again later.').first()).toBeVisible({ timeout: 20_000 });
    await expect(message).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible();
  });
  test('L209: nothing goes onto a sent report by itself; an empty dry run clears the queue only when the report holds the values', async ({ page }) => {
    await mockQueued(page);
    const posts: { dry_run?: boolean }[] = [];
    let answers: unknown = SENT.answers;
    const cors = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
    await page.route(`${P6_API}/submissions/990`, (route) => (route.request().method() === 'GET'
      ? route.fulfill({ headers: cors, contentType: 'application/json', body: JSON.stringify({ submission: { ...SENT, answers, can: { edit: true, request_edit: false } } }) })
      : route.fallback()));
    await page.route(`${P6_API}/submissions/990/edits`, (route) => {
      if (route.request().method() !== 'POST') return route.fulfill({ status: 204, headers: cors });
      posts.push(route.request().postDataJSON() as { dry_run?: boolean });
      return route.fulfill({ headers: cors, contentType: 'application/json', body: JSON.stringify({ missing: [], errors: [], warnings: [], changes: [] }) });
    });
    await page.goto('/forms/990');
    await expect(button(page, 'Review and send')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Preview & submit' })).toHaveCount(0);
    await page.waitForTimeout(2000);
    expect(posts).toEqual([]);
    await button(page, 'Review and send').click();
    await button(page, 'Review changes').click();
    // L210.5: the report holds other values, so the queue stays and Discard is offered.
    await expect(button(page, 'Discard these changes')).toBeVisible();
    expect(await page.evaluate(() => window.localStorage.getItem('offline:u1:queue:990'))).not.toBeNull();
    const held = JSON.parse(JSON.stringify(SENT.answers)) as { churches: Record<string, Record<string, unknown>> };
    held.churches.church_1.members = 391;
    held.churches.church_2.tithe = 9800000;
    answers = held;
    await page.goto('/forms/990?edit=1');
    await button(page, 'Review changes').click();
    await expect.poll(() => page.evaluate(() => window.localStorage.getItem('offline:u1:queue:990'))).toBeNull();
    expect(posts.map((p) => p.dry_run)).toEqual([true, true]);
  });
  for (const scheme of SCHEMES) {
    for (const s of SHOTS) {
      test(`${s.name} ${scheme}`, async ({ page }) => {
        await page.emulateMedia({ colorScheme: scheme });
        if (s.queued) await mockQueued(page, s.who);
        else await mockP7(page, { emptyHome: s.emptyHome });
        if (s.gone) {
          await page.route(`${P6_API}/submissions/990`, (route) => (route.request().method() === 'GET'
            ? route.fulfill({ status: 403, headers: { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*' }, contentType: 'application/json', body: JSON.stringify({ error: { code: 'forbidden', message: 'You may not see this report.' } }) })
            : route.fallback()));
        }
        for (const v of SIZES) {
          if (s.name === 'my-reports-panel' && v.width < 1200) continue;
          // a tall window so the whole page is in one image (the page scrolls inside the shell)
          await page.setViewportSize({ width: v.width, height: v.tall });
          await page.goto(s.route, { waitUntil: 'load' });
          await page.waitForTimeout(3000);
          if (s.act) {
            await s.act(page, v.width);
            await page.waitForTimeout(2000);
          }
          await page.screenshot({ path: path.join(OUT, `${s.name}-${v.size}-${scheme}.png`), fullPage: false });
        }
      });
    }
  }
});
