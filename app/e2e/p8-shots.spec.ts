import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { mockP8, type P8Who } from './p8-mocks';

/**
 * Phase 8 screenshots and screen checks with a mocked API (no backend). Skipped in the default e2e run.
 *   P8_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8178 npx playwright test e2e/p8-shots.spec.ts --project=desktop
 * Serve an `npx expo export --platform web` build at E2E_BASE_URL. Output: P8_SHOTS_DIR (default design/p8, gitignored).
 */
const ENABLED = !!process.env.P8_SHOTS;
const OUT = process.env.P8_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p8');
const SIZES = [{ size: '1440', width: 1440, tall: 2000 }, { size: '390', width: 390, tall: 3600 }];
const SCHEMES = ['light', 'dark'] as const;

/** Chooses an option of one of the app's dropdowns (`<label>: <chosen>` opens it). */
async function choose(page: Page, label: string, option: string) {
  await page.getByRole('button', { name: new RegExp(`^${label}: `) }).click();
  await page.getByRole('button', { name: option, exact: true }).last().click();
}

const toZone = (page: Page) => choose(page, 'Zone', 'Central Kampala Zone');
const toDistrict = (page: Page) => choose(page, 'District', 'Makerere');
const toChurch = async (page: Page) => {
  await toDistrict(page);
  await choose(page, 'Church', 'Kikoni');
};

const SHOTS: { name: string; route: string; who?: P8Who; act?: (page: Page, width: number) => Promise<void> }[] = [
  { name: 'home-conference', route: '/dashboard' },
  { name: 'home-zone', route: '/dashboard', act: toZone },
  { name: 'home-district', route: '/dashboard', act: toDistrict },
  { name: 'home-church', route: '/dashboard', act: toChurch },
  { name: 'reports-president', route: '/reports' },
  { name: 'reports-treasurer', route: '/reports', who: 'treasurer' },
  // At 1440 a report opens beside the tree; at 390 the same tap opens the report page.
  { name: 'reports-panel', route: '/reports', act: async (page, width) => { if (width >= 1200) await page.getByRole('button', { name: /Q4 2026: Submitted$/ }).first().click(); } },
  { name: 'reports-late-only', route: '/reports', act: (page) => choose(page, 'Status', 'Submitted late') },
  { name: 'reports-waive', route: '/reports', act: async (page) => { await page.getByRole('button', { name: /^Waive: / }).click(); } },
  { name: 'churches-list', route: '/churches' },
  { name: 'churches-district', route: '/churches?district=7' },
  { name: 'churches-rename', route: '/churches?district=7', act: (page) => page.getByRole('button', { name: 'Edit: Makerere' }).click() },
  { name: 'staff', route: '/staff' },
  { name: 'staff-filtered', route: '/staff', act: (page) => choose(page, 'Role', 'District Pastor') },
];

test.describe('p8 screens', () => {
  test.skip(!ENABLED, 'set P8_SHOTS=1');
  test.setTimeout(600_000);

  test('the Home asks for one window and the chosen place', async ({ page }) => {
    const { requests } = await mockP8(page);
    const last = () => requests.filter((r) => r.path === 'dashboard').pop()?.search ?? '';
    await page.goto('/dashboard');
    // L232.2: the first request names no year.
    await expect.poll(last).toContain('range=year');
    expect(last()).not.toContain('year=');
    await toChurch(page);
    await expect.poll(last).toContain('zone=1&district=7&church=90');
    await expect(page.getByText('Not available for one church')).toBeVisible();
    await expect(page.getByText('Makerere district').first()).toBeVisible();
    await choose(page, 'Month or quarter', 'Q2 2026');
    await expect.poll(last).toContain('range=quarter&period=2');
  });

  test('the roster waives and undoes; late only hides the export', async ({ page }) => {
    const { requests } = await mockP8(page);
    await page.goto('/reports');
    await expect(page.getByRole('button', { name: 'Export Excel' })).toBeVisible();
    await page.getByRole('button', { name: /^Waive: / }).click();
    await page.getByRole('textbox', { name: 'Reason' }).fill('Between pastors');
    const rosterReads = () => requests.filter((r) => r.path === 'submissions/roster').length;
    const before = rosterReads();
    await page.getByRole('button', { name: 'Waive', exact: true }).last().click();
    await expect.poll(() => requests.find((r) => r.method === 'POST' && r.path === 'waivers')?.body).toEqual({ form_id: 21, period_id: 4, subject_type: 'district', subject_id: 9, reason: 'Between pastors' });
    await expect.poll(rosterReads).toBeGreaterThan(before);
    await expect(page.getByText('Waived: The district is between pastors this quarter.')).toBeVisible();
    await page.getByRole('button', { name: /^Undo waiver: / }).click();
    await expect.poll(() => requests.some((r) => r.method === 'DELETE' && r.path === 'waivers/55')).toBe(true);
    await choose(page, 'Status', 'Submitted late');
    await expect(page.getByRole('button', { name: 'Export Excel' })).toHaveCount(0);
    await expect(page.getByText('Export is not offered while only late reports are shown', { exact: false })).toBeVisible();
    expect(requests.some((r) => r.path === 'submissions/roster' && r.search.includes('unit=received'))).toBe(true);
    await choose(page, 'Department', 'All departments');
    await expect.poll(() => requests.filter((r) => r.path === 'submissions/roster').pop()?.search).not.toMatch(/unit=|department=/);
  });

  test('an officer renames with the name and type only, and has no add', async ({ page }) => {
    const { requests } = await mockP8(page);
    await page.goto('/churches?district=7');
    await page.getByRole('button', { name: 'Edit: Kikoni' }).click();
    await page.getByRole('textbox', { name: 'Church name' }).fill('Kikoni Central');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect.poll(() => requests.find((r) => r.method === 'PUT' && r.path === 'churches/90')?.body).toEqual({ name: 'Kikoni Central', type: 'organised' });
    await expect(page.getByRole('button', { name: 'Add church' })).toHaveCount(0);
  });

  test('a screen whose script cannot be loaded says so with Try again, never a blank page', async ({ page, context }) => {
    await mockP8(page);
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    // the preload of the menu's screens has run; Notifications is not in the menu, so it was never loaded
    await page.waitForTimeout(3000);
    await context.setOffline(true);
    await page.getByRole('link', { name: /^Notifications/ }).click();
    const message = page.getByText('This page is not saved on this device yet. Connect once to open it.');
    await expect(message).toBeVisible({ timeout: 20_000 });
    await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible();
    // the address and the menu stay: only the screen is replaced
    await expect(page).toHaveURL(/\/notifications$/);
    await expect(page.getByRole('link', { name: 'Staff' })).toBeVisible();
    await page.screenshot({ path: path.join(OUT, 'screen-not-stored-1440-light.png') });
    // Home leaves the failed screen; back online, opening it again and Try again fetches the script.
    await page.getByRole('button', { name: 'Home', exact: true }).last().click();
    await expect(message).toHaveCount(0);
    await page.getByRole('link', { name: /^Notifications/ }).click();
    await expect(message).toBeVisible({ timeout: 20_000 });
    await context.setOffline(false);
    await page.getByRole('button', { name: 'Try again' }).click();
    await expect(page).toHaveURL(/\/notifications$/);
    await expect(page.getByRole('button', { name: /^Showing all/ })).toBeVisible({ timeout: 30_000 });
    await expect(message).toHaveCount(0);
  });

  test('an officer typing an admin address lands on Home', async ({ page }) => {
    await mockP8(page);
    for (const route of ['/admin/reference?tab=targets', '/admin/users', '/approvals', '/backups']) {
      await page.goto(route);
      await expect(page, route).toHaveURL(/\/dashboard$/);
    }
  });

  for (const scheme of SCHEMES) {
    for (const s of SHOTS) {
      test(`${s.name} ${scheme}`, async ({ page }) => {
        await page.emulateMedia({ colorScheme: scheme });
        await mockP8(page, s.who);
        for (const v of SIZES) {
          if (s.name === 'reports-panel' && v.width < 1200) continue;
          // a tall window so the whole page is in one image (the page scrolls inside the shell)
          await page.setViewportSize({ width: v.width, height: v.tall });
          await page.goto(s.route, { waitUntil: 'load' });
          await page.waitForTimeout(2500);
          if (s.act) {
            await s.act(page, v.width);
            await page.waitForTimeout(1500);
          }
          await page.screenshot({ path: path.join(OUT, `${s.name}-${v.size}-${scheme}.png`), fullPage: false });
        }
      });
    }
  }
});
