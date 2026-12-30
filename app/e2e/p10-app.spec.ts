import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { CONFIG } from './p2-mocks';
import { API, mockP8 } from './p8-mocks';
import { mockConsole } from './p9-console-mocks';

/**
 * Phase 10, the app's part, with a mocked API: maintenance, the reference on errors, the web reload, the request
 * headers and the sync health report; and screenshots of the phone-only screens (update, app lock), which the
 * browser shows through the development gallery. Skipped by default. Needs the Expo web dev server:
 *   P10_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8092 npx playwright test e2e/p10-app.spec.ts --project=desktop
 */
const ENABLED = !!process.env.P10_SHOTS;
const OUT = process.env.P10_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p10');
const LOOKS = (['1440', '390'] as const).flatMap((size) => (['light', 'dark'] as const).map((scheme) => ({ size, scheme })));
const REFERENCE = 'K7Q2M9XD4TWP';
const CORS = {
  'access-control-allow-origin': '*',
  'access-control-allow-headers': '*',
  'access-control-allow-methods': '*',
  'access-control-expose-headers': 'X-Request-Id',
};
const MAINTENANCE = {
  message: { en: 'We are updating the system. Your drafts are safe.', lg: null },
  started_at: '2026-12-29T18:00:00+03:00',
  expected_end_at: '2026-12-29T19:00:00+03:00',
};

const shot = async (page: Page, size: string, scheme: string, name: string) => {
  await page.waitForTimeout(600);
  await page.screenshot({ path: path.join(OUT, `${name}-${size}-${scheme}.png`) });
};
const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

/** Registered after the base mock, so it answers first. */
async function override(page: Page, pattern: string | RegExp, status: number, body: unknown, headers: Record<string, string> = {}) {
  await page.route(pattern, async (route) => {
    if (route.request().method() === 'OPTIONS') return route.fallback();
    await route.fulfill({ status, headers: { ...CORS, ...headers }, contentType: 'application/json', body: JSON.stringify(body) });
  });
}
const configWith = (extra: object) => ({ ...CONFIG, ...extra });

test.describe('p10 app', () => {
  test.skip(!ENABLED, 'set P10_SHOTS=1');
  test.setTimeout(600_000);

  for (const { size, scheme } of LOOKS) {
    const look = async (page: Page) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 900 : 844 });
      await page.emulateMedia({ colorScheme: scheme });
    };

    test(`maintenance ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      await mockP8(page);
      await override(page, `${API}/config`, 200, configWith({ maintenance: MAINTENANCE }));
      await page.goto('/dashboard');
      await expect(page.getByRole('heading', { name: 'Down for maintenance' })).toBeVisible();
      await expect(page.getByText(MAINTENANCE.message.en)).toBeVisible();
      await expect(page.getByText(/^Expected back: /)).toBeVisible();
      await expect(page.getByRole('button', { name: 'IT administrator sign-in' })).toHaveCount(0);
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await shot(page, size, scheme, 'maintenance');
    });

    test(`maintenance signed out ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      await mockP8(page);
      await page.context().addInitScript(() => window.localStorage.removeItem('auth.token'));
      await override(page, `${API}/config`, 200, configWith({ maintenance: MAINTENANCE }));
      await page.goto('/login');
      await expect(page.getByRole('heading', { name: 'Down for maintenance' })).toBeVisible();
      await shot(page, size, scheme, 'maintenance-signed-out');
      await page.getByRole('button', { name: 'IT administrator sign-in' }).click();
      await expect(page.getByRole('heading', { name: 'Down for maintenance' })).toHaveCount(0);
      await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeVisible();
    });

    test(`reference on an error ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      await mockP8(page);
      await override(page, new RegExp(`${API}/dashboard(\\?.*)?$`), 500, { error: { code: 'server_error', message: 'Something went wrong on the server.' } }, { 'x-request-id': REFERENCE });
      await page.goto('/dashboard');
      await expect(page.getByText(`Reference: ${REFERENCE}`).first()).toBeVisible();
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await shot(page, size, scheme, 'reference');
    });

    for (const [show, heading] of [['update', 'Update the app'], ['locked', 'App locked'], ['setup', 'Set up a screen lock'], ['warn', 'This phone has no screen lock']] as const) {
      test(`${show} screen ${size} ${scheme}`, async ({ page }) => {
        await look(page);
        await mockConsole(page);
        await page.goto(`/gallery/blocking?show=${show}`);
        await expect(page.getByRole('heading', { name: heading })).toBeVisible();
        expect(await sideways(page)).toBeLessThanOrEqual(0);
        await shot(page, size, scheme, show === 'update' ? 'update' : `lock-${show}`);
      });
    }
  }

  test('an IT admin works through maintenance', async ({ page }) => {
    await mockConsole(page);
    await override(page, `${API}/config`, 200, configWith({ maintenance: MAINTENANCE }));
    await page.goto('/admin');
    await expect(page.getByText('Administration').first()).toBeVisible();
    await page.waitForTimeout(1500);
    await expect(page.getByRole('heading', { name: 'Down for maintenance' })).toHaveCount(0);
  });

  test('the screen goes when maintenance ends', async ({ page }) => {
    await page.clock.install();
    await mockP8(page);
    let on = true;
    await page.route(`${API}/config`, async (route) => {
      if (route.request().method() === 'OPTIONS') return route.fallback();
      await route.fulfill({ status: 200, headers: CORS, contentType: 'application/json', body: JSON.stringify(configWith({ maintenance: on ? MAINTENANCE : null })) });
    });
    await page.goto('/dashboard');
    await expect(page.getByRole('heading', { name: 'Down for maintenance' })).toBeVisible();
    on = false;
    await page.clock.runFor(61_000);
    await expect(page.getByRole('heading', { name: 'Down for maintenance' })).toHaveCount(0);
  });

  test('every request carries the three headers, and the queue state is posted', async ({ page }) => {
    const { requests } = await mockP8(page);
    const headers: Record<string, string>[] = [];
    page.on('request', (r) => { if (r.url().startsWith(API) && r.method() !== 'OPTIONS') headers.push(r.headers()); });
    await page.goto('/churches');
    await expect.poll(() => requests.some((r) => r.path === 'me/sync-health' && r.method === 'POST')).toBe(true);
    const body = requests.find((r) => r.path === 'me/sync-health')!.body as Record<string, unknown>;
    expect(Object.keys(body).sort()).toEqual(['failed', 'last_error_code', 'last_success_at', 'oldest_queued_seconds', 'queued']);
    await expect.poll(() => headers.some((h) => h['x-app-screen'] === '/churches')).toBe(true);
    for (const h of headers) {
      expect(h['x-app-client']).toBe('web');
      expect(h['x-app-version']).toMatch(/^1\.0\.0\+[0-9a-f]{7,}$/);
    }
  });

  test('the web reloads once for a new release', async ({ page }) => {
    await mockP8(page);
    await override(page, `${API}/config`, 200, configWith({ app: { min_version: { android: null, ios: null }, store_url: { android: null, ios: null }, release: { version: '1.0.0', commit: 'fffffff' } } }));
    let loads = 0;
    page.on('load', () => { loads++; });
    await page.goto('/churches');
    await expect.poll(() => loads).toBe(2);
    await page.waitForTimeout(5000);
    expect(loads).toBe(2);
  });

  test('a release learned while working waits behind a banner, until Home', async ({ page }) => {
    await page.clock.install();
    await mockP8(page);
    let commit: string | null = null;
    let answered = 0;
    await page.route(`${API}/config`, async (route) => {
      if (route.request().method() === 'OPTIONS') return route.fallback();
      answered++;
      const app = { min_version: { android: null, ios: null }, store_url: { android: null, ios: null }, release: { version: '1.0.0', commit } };
      await route.fulfill({ status: 200, headers: CORS, contentType: 'application/json', body: JSON.stringify(configWith({ app })) });
    });
    let loads = 0;
    page.on('load', () => { loads++; });
    await page.goto('/churches');
    // The app has started and has had its first answer: what follows is not the cold start.
    await expect(page.getByRole('link', { name: 'Home' }).first()).toBeVisible({ timeout: 120_000 });
    await expect.poll(() => answered).toBeGreaterThan(0);
    commit = 'fffffff';
    await page.clock.runFor(6 * 60_000);
    await page.evaluate(() => window.dispatchEvent(new Event('visibilitychange')));
    await expect(page.getByText('A new version is ready')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Reload' })).toBeVisible();
    expect(loads).toBe(1);
    for (const { size, scheme } of LOOKS) {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 900 : 844 });
      await page.emulateMedia({ colorScheme: scheme });
      await page.clock.runFor(1000);
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await page.screenshot({ path: path.join(OUT, `new-release-${size}-${scheme}.png`) });
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.getByRole('link', { name: 'Home' }).first().click();
    await expect.poll(() => loads).toBe(2);
  });

  test('the web has no app lock switch', async ({ page }) => {
    await mockP8(page);
    await page.goto('/profile?tab=security');
    await expect(page.getByText('Devices').first()).toBeVisible();
    await expect(page.getByRole('switch', { name: 'Lock the app' })).toHaveCount(0);
  });

  for (const { size, scheme } of LOOKS) {
    test(`store link settings ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize({ width: Number(size), height: 1000 });
      await page.emulateMedia({ colorScheme: scheme });
      await mockConsole(page);
      const item = (key: string, value: string) => ({ key, type: 'url', value, default: '', public: false, applies: 'now', pending: null });
      await override(page, `${API}/admin/settings`, 200, {
        settings: { name: 'Central Uganda Conference', logo_url: null, default_language: 'en', default_currency: 'UGX', due_offset_days: 7, reminder_days_before: [3], reminder_days_after: [2] },
        groups: [{ key: 'app', items: [item('app.store_url.android', 'https://play.google.com/store/apps/details?id=example'), item('app.store_url.ios', '')] }],
      });
      await page.goto('/admin/settings?section=app');
      await expect(page.getByText('Android store link')).toBeVisible();
      await expect(page.getByText('iPhone store link')).toBeVisible();
      await shot(page, size, scheme, 'settings-app');
    });
  }
});
