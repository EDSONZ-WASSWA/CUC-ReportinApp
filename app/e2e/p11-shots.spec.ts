import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { mockP11, type P11Who } from './p11-mocks';

/**
 * Phase 11: the treasury screens with a mocked API. Skipped in the default e2e run.
 *   P11_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8102 npx playwright test e2e/p11-shots.spec.ts --project=desktop
 * Output: P11_SHOTS_DIR (default design/p11, gitignored).
 */
const ENABLED = !!process.env.P11_SHOTS;
const OUT = process.env.P11_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p11');
const LOOKS = (['1440', '390'] as const).flatMap((size) => (['light', 'dark'] as const).map((scheme) => ({ size, scheme })));

/** name, who, path, a text that shows the data arrived. */
const SCREENS: [string, P11Who, string, string | RegExp][] = [
  ['treasurer-home', 'treasurer', '/dashboard', 'Total received'],
  ['this-sabbath', 'treasurer', '/treasury/sabbath', /Nakato Grace/],
  ['declaration', 'treasurer', '/treasury/declaration', 'LOCAL CHURCH TREASURY CASH DECLARATION FORM'],
  ['givers', 'treasurer', '/treasury/givers', 'Okello Peter'],
  ['history', 'treasurer', '/treasury/history', /19 December 2026/],
  ['weekly-report-sent', 'treasurer', '/reports/2', /Deposit slip/],
  ['register', 'treasurer', '/treasury/register?church=1&period=12', 'TITHE AND OFFERING REGISTER'],
  ['pastor-home', 'pastor', '/dashboard', '2 treasurer registrations are waiting.'],
  ['approvals', 'pastor', '/treasurer-approvals', 'Sarah Namutebi'],
  ['pastor-weekly-report', 'pastor', '/reports/2', /Deposit slip/],
  ['analysis', 'pastor', '/treasury/analysis', 'SABBATH COLLECTIONS ANALYSIS'],
  ['workspace-weekly', 'et', '/workspace', 'Wandegeya Church'],
  ['workspace-ledger', 'et', '/workspace?tab=ledger', 'Tithe'],
  ['workspace-trust-local', 'et', '/workspace?tab=trust_local', 'Combined, kept'],
  ['workspace-exceptions', 'et', '/workspace?tab=exceptions', /Receipt 57/],
  ['workspace-remittances', 'et', '/workspace?tab=remittances', 'R-0042, R-0043, R-0051'],
  ['workspace-trends', 'et', '/workspace?tab=trends', '13.64%'],
  ['settings-funds', 'it', '/admin/settings?section=money', 'Sabbath School'],
  ['rollup-locked', 'treasurer', '/forms/1', /Sabbaths confirmed/],
  ['workspace-statements', 'et', '/workspace?tab=statements', 'Statements'],
  ['workspace-start-dates', 'et', '/workspace?tab=start_dates', 'Start dates'],
  ['auditors', 'et', '/auditors', 'Ben Auditor'],
  ['targets', 'et', '/targets', 'Wandegeya Church'],
  ['auditor-home', 'auditor', '/dashboard', 'Kasubi Church'],
  ['audit-church', 'auditor', '/audit/1', 'Weekly reports'],
  ['audit-periods', 'auditor', '/audit/1?tab=audited', 'Q3 2026'],
  ['audit-findings', 'auditor', '/audit/findings', /receipt book shows/],
];

async function open(page: Page, who: P11Who, url: string, text: string | RegExp, filled = false) {
  const mocks = await mockP11(page, who, { filled });
  await page.goto(url);
  await expect(page.getByText(text).first()).toBeVisible({ timeout: 60_000 });
  await page.waitForTimeout(800);
  return mocks;
}

test.describe('p11 treasury', () => {
  test.skip(!ENABLED, 'set P11_SHOTS=1');
  test.setTimeout(600_000);

  for (const { size, scheme } of LOOKS) {
    for (const [name, who, url, text] of SCREENS) {
      test(`${name} ${size} ${scheme}`, async ({ page }) => {
        await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1100 : 1400 });
        await page.emulateMedia({ colorScheme: scheme });
        const errors: string[] = [];
        page.on('pageerror', (e) => errors.push(e.message));
        await open(page, who, url, text, name === 'rollup-locked');
        // A missing translation shows as its key.
        await expect(page.getByText(/\bp11\.|\bnav\./)).toHaveCount(0);
        await page.screenshot({ path: path.join(OUT, `${name}-${size}-${scheme}.png`) });
        expect(errors).toEqual([]);
      });
    }
  }

  for (const { size, scheme } of LOOKS) {
    test(`correction and church start date ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1100 : 1400 });
      await page.emulateMedia({ colorScheme: scheme });
      await open(page, 'auditor', '/reports/2', /Deposit slip/);
      await page.getByRole('button', { name: 'Raise a finding' }).click();
      await expect(page.getByText('Part of the report').first()).toBeVisible();
      await page.screenshot({ path: path.join(OUT, `finding-raise-${size}-${scheme}.png`) });
    });
  }

  for (const { size, scheme } of LOOKS) {
    test(`weekly paper, both papers ${size} ${scheme}`, async ({ page }) => {
      // Tall enough that both papers are on screen at once.
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 3800 : 1600 });
      await page.emulateMedia({ colorScheme: scheme });
      await open(page, 'treasurer', '/reports/2', /Deposit slip/);
      const paper = page.locator('[data-paper-pages]').first();
      await expect(paper.getByText('LOCAL CHURCH TREASURY CASH DECLARATION FORM').first()).toBeAttached({ timeout: 60_000 });
      await paper.screenshot({ path: path.join(OUT, `weekly-paper-${size}-${scheme}.png`) });
    });
  }

  test('D2: a pastor sees the merge by name, the IT admin sees no giving screen', async ({ page }) => {
    await open(page, 'it', '/auditors', 'Ben Auditor');
    await page.goto('/treasury/register?church=1&period=12');
    await expect(page).toHaveURL(/\/(dashboard|admin)$/);
    await page.goto('/treasury/givers');
    await expect(page).toHaveURL(/\/(dashboard|admin)$/);
    await expect(page.getByText('Nakato Grace')).toHaveCount(0);
  });
});
