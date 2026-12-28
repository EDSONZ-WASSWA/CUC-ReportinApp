import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import type { APIRequestContext, Page } from '@playwright/test';

import { expect, test } from './fixtures';

/**
 * Phase 5 screenshots against a real API and scratch database (no mocks), at 1440 and 390 px, light and dark.
 * Skipped unless P5_REAL_SHOTS=1. Run it after the p5-builder flow (it uses the accounts of the demo seed, password demo123):
 *   P5_REAL_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8132 E2E_API_BASE_URL=http://127.0.0.1:8131/api/v1 \
 *     npx playwright test e2e/p5-real-shots.spec.ts --project=desktop
 * Output: P5_REAL_SHOTS_DIR (default design/p5/real, gitignored).
 */
const ENABLED = !!process.env.P5_REAL_SHOTS;
const API = process.env.E2E_API_BASE_URL ?? 'http://127.0.0.1:8001/api/v1';
const OUT = process.env.P5_REAL_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p5/real');
const PASSWORD = process.env.P5_PASSWORD ?? 'demo123';
const SCHEMES = ['light', 'dark'] as const;
const FORM = 'personal_ministries_q'; // a one-page form with a table, for the builder screens
const REVIEWED = 'youth_q'; // gets a change sent for review, for the review screens

async function tokenFor(request: APIRequestContext, identifier: string): Promise<string> {
  const res = await request.post(`${API}/auth/login`, { data: { identifier, password: PASSWORD, device_name: 'p5-shots' }, headers: { Accept: 'application/json' } });
  expect(res.status()).toBe(200);
  return (await res.json()).token as string;
}

async function openAs(page: Page, request: APIRequestContext, identifier: string, route: string, scheme: 'light' | 'dark', width: number, height: number) {
  const token = await tokenFor(request, identifier);
  await page.setViewportSize({ width, height });
  await page.emulateMedia({ colorScheme: scheme });
  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  await page.evaluate((t) => window.localStorage.setItem('auth.token', t), token);
  await page.goto(route, { waitUntil: 'domcontentloaded' });
}

const shot = (page: Page, name: string, w: number, scheme: string, full = false) => page.screenshot({ path: path.join(OUT, `${name}_${w}_${scheme}.png`), fullPage: full });

test.describe('p5 real screenshots', () => {
  test.skip(!ENABLED, 'set P5_REAL_SHOTS=1');
  test.setTimeout(900_000);

  test.beforeAll(() => fs.mkdirSync(OUT, { recursive: true }));

  test('setup: a change to youth_q waits for the owner', async ({ request }) => {
    const admin = await tokenFor(request, 'admin@cuc.org');
    const headers = { Authorization: `Bearer ${admin}`, Accept: 'application/json', 'Content-Type': 'application/json' };
    const detail = await (await request.get(`${API}/design/forms/${REVIEWED}`, { headers })).json();
    if (detail.draft?.state === 'in_review') return;
    const def = JSON.parse(JSON.stringify((detail.draft ?? detail.published).definition));
    const fieldsSection = (def.sections as { layout: string; fields?: unknown[] }[]).find((s) => s.layout === 'fields' && Array.isArray(s.fields));
    fieldsSection?.fields?.push({ key: 'camps_held', type: 'integer', label: { en: 'Camps held this quarter', lg: null } });
    def.description = { en: 'Quarterly youth activities of the district.', lg: null };
    const put = await request.put(`${API}/design/forms/${REVIEWED}/draft`, { headers, data: { definition: def } });
    expect(put.status()).toBe(200);
    const sub = await request.post(`${API}/design/forms/${REVIEWED}/submit-review`, { headers, data: {} });
    expect(sub.status()).toBe(200);
  });

  for (const scheme of SCHEMES) {
    test(`builder screens at 1440 (${scheme})`, async ({ page, request }) => {
      await openAs(page, request, 'admin@cuc.org', '/admin/forms', scheme, 1440, 1000);
      await expect(page.getByText('Form builder').first()).toBeVisible({ timeout: 90_000 });
      await page.waitForTimeout(1500);
      await shot(page, 'list', 1440, scheme);

      await page.goto(`/admin/forms/${FORM}`, { waitUntil: 'domcontentloaded' });
      await expect(page.getByRole('button', { name: 'Save draft' })).toBeVisible({ timeout: 90_000 });
      await page.waitForTimeout(1200);
      await shot(page, 'canvas', 1440, scheme);

      await page.getByTestId('drag-handle').nth(3).locator('xpath=following-sibling::*[1]').click().catch(() => undefined);
      const fieldButton = page.getByRole('button', { name: /^Number of /i }).first();
      if (await fieldButton.count()) await fieldButton.click();
      await page.waitForTimeout(600);
      await shot(page, 'property-panel', 1440, scheme);

      await page.getByRole('radio', { name: 'Preview' }).click();
      await expect(page.getByText('Sample answers only', { exact: false })).toBeVisible({ timeout: 60_000 });
      await page.waitForTimeout(2500);
      await shot(page, 'preview-tab', 1440, scheme);

      await page.getByRole('radio', { name: 'Settings' }).click();
      await expect(page.getByText('Sent to').first()).toBeVisible();
      await page.waitForTimeout(1200);
      await shot(page, 'settings-ticks', 1440, scheme, true);

      await page.getByRole('radio', { name: 'Translations' }).click();
      await page.waitForTimeout(1200);
      await shot(page, 'translations', 1440, scheme);

      await page.getByRole('radio', { name: 'Home' }).click();
      await page.waitForTimeout(1500);
      await shot(page, 'home-tab', 1440, scheme, true);

      await page.getByRole('radio', { name: 'History' }).click();
      await page.waitForTimeout(1000);
      await shot(page, 'history', 1440, scheme);
    });

    test(`import report and audit detail at 1440 (${scheme})`, async ({ page, request }) => {
      // A file exported from the API, imported as a new form: the report lists what the checks found.
      const admin = await tokenFor(request, 'admin@cuc.org');
      const exp = await request.get(`${API}/design/forms/${FORM}/export`, { headers: { Authorization: `Bearer ${admin}`, Accept: 'application/json' } });
      expect(exp.status()).toBe(200);
      const file = path.join(os.tmpdir(), `p5-${FORM}.cucform.json`);
      fs.writeFileSync(file, await exp.body());

      await openAs(page, request, 'admin@cuc.org', '/admin/forms', scheme, 1440, 1000);
      await expect(page.getByText('Form builder').first()).toBeVisible({ timeout: 90_000 });
      await page.getByRole('button', { name: 'Import a form' }).click();
      page.on('filechooser', (fc) => { void fc.setFiles(file); });
      await page.getByRole('dialog').getByRole('button').filter({ hasText: /choose|file/i }).first().click();
      await page.waitForTimeout(1200);
      const key = page.getByRole('dialog').getByLabel(/key/i).first();
      if (await key.count()) await key.fill(`ministries_copy_${scheme}_${Date.now().toString(36)}`);
      await shot(page, 'import-before', 1440, scheme);
      const importButton = page.getByRole('dialog').getByRole('button', { name: /^Import/ }).last();
      await importButton.click();
      await page.waitForTimeout(3000);
      await shot(page, 'import-report', 1440, scheme);

      await page.goto('/admin/audit', { waitUntil: 'domcontentloaded' });
      await expect(page.getByText(/^Form (draft|published|sent for review|review)/).first()).toBeVisible({ timeout: 90_000 });
      await page.getByText(/^Form (published|sent for review|draft saved)/).first().click();
      await page.waitForTimeout(1200);
      await shot(page, 'audit-detail', 1440, scheme);
    });

    for (const width of [1440, 390] as const) {
      test(`review screens at ${width} (${scheme})`, async ({ page, request }) => {
        await openAs(page, request, 'youth@cuc.org', '/requests/forms', scheme, width, width === 390 ? 844 : 1000);
        await expect(page.getByText('Waiting for your approval')).toBeVisible({ timeout: 90_000 });
        await page.waitForTimeout(1500);
        await shot(page, 'requests', width, scheme);
        await page.getByRole('button', { name: /^YOUTH MINISTRIES REPORTING ACTIVITIES/i }).first().click();
        await expect(page.getByText('What changes', { exact: false }).first()).toBeVisible({ timeout: 60_000 });
        await page.waitForTimeout(1500);
        await shot(page, 'review', width, scheme, true);
        await page.getByRole('radio', { name: 'Preview' }).click();
        await page.waitForTimeout(2500);
        await shot(page, 'review-preview', width, scheme, width === 390);
        if (width === 390) {
          await page.getByRole('tab', { name: 'Paper' }).click();
          await page.waitForTimeout(2500);
          await shot(page, 'review-paper', width, scheme, true);
        }
      });
    }

    test(`read-only builder at 390 (${scheme})`, async ({ page, request }) => {
      await openAs(page, request, 'admin@cuc.org', `/admin/forms/${FORM}`, scheme, 390, 844);
      await expect(page.getByText('Open on a computer to edit', { exact: false })).toBeVisible({ timeout: 90_000 });
      await page.waitForTimeout(1200);
      await shot(page, 'builder-readonly', 390, scheme, true);
      await page.getByRole('radio', { name: 'Preview' }).click();
      await page.waitForTimeout(2500);
      await shot(page, 'builder-readonly-preview', 390, scheme, true);
    });
  }
});
