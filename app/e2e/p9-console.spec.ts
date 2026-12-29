import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { mockConsole } from './p9-console-mocks';

/**
 * Phase 9: the console, configuration, privacy and deletion screens, with a mocked API. Skipped by default.
 *   P9_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8179 npx playwright test e2e/p9-console.spec.ts --project=desktop
 */
const ENABLED = !!process.env.P9_SHOTS;
const OUT = process.env.P9_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p9');
const LOOKS = (['1440', '390'] as const).flatMap((size) => (['light', 'dark'] as const).map((scheme) => ({ size, scheme })));

const shot = async (page: Page, size: string, scheme: string, name: string) => {
  await page.waitForTimeout(600);
  await page.screenshot({ path: path.join(OUT, `${name}-${size}-${scheme}.png`) });
};
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true });
const sent = (requests: { method: string; path: string; body: unknown }[], p: string) =>
  requests.filter((r) => r.method !== 'GET' && r.path === p).map((r) => r.body as Record<string, unknown>);
const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

/** A choice of a dropdown, on a wide screen or a phone. */
async function choose(page: Page, label: string, option: string) {
  await page.getByRole('button', { name: new RegExp(`^${label}: `) }).click();
  await page.getByRole('button', { name: option, exact: true }).last().click();
}

test.describe('p9 console and configuration', () => {
  test.skip(!ENABLED, 'set P9_SHOTS=1');
  test.setTimeout(600_000);

  for (const { size, scheme } of LOOKS) {
    const look = async (page: Page) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1400 : 2000 });
      await page.emulateMedia({ colorScheme: scheme });
    };

    test(`console home and backups ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      await mockConsole(page);
      await page.goto('/dashboard');
      await expect(page).toHaveURL(/\/admin$/);
      await expect(page.getByText('3 registrations are waiting')).toBeVisible();
      await expect(page.getByText('No restore has been tested in 90 days')).toBeVisible();
      for (const gone of ['Approvals', 'Backups', 'Administration']) await expect(page.getByRole('link', { name: gone, exact: true }).and(page.locator('[aria-selected]'))).toHaveCount(0);
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await shot(page, size, scheme, 'console');

      await page.getByRole('link', { name: /backup has succeeded in 26 hours/ }).click();
      await expect(page).toHaveURL(/\/admin\/backups$/);
      await expect(page.getByText('cuc-backup-20261223-230000.sql.gz.enc')).toBeVisible();
      await button(page, 'Back up now').click();
      await expect(page.getByText('A backup is already running.', { exact: false })).toBeVisible();
      // wide screens keep the sections beside the page; a phone has a way back
      if (size === '1440') await expect(page.getByRole('link', { name: 'Overview' })).toBeVisible();
      else await expect(page.getByRole('link', { name: 'Console' })).toBeVisible();
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await shot(page, size, scheme, 'backups');
    });

    test(`reporting policies ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockConsole(page);
      await page.goto('/admin/reporting');
      await expect(page.getByText('Due 5 days after the period ends')).toBeVisible();
      await expect(page.getByText('Approved by CUC Executive Committee, reference MIN 41/2026', { exact: false })).toBeVisible();
      await page.getByRole('textbox', { name: /Days after the period ends/ }).fill('12');
      await button(page, 'Preview').click();
      await expect(page.getByText(/^Periods: February 2027/)).toBeVisible();
      await expect(button(page, 'Save the change')).toBeDisabled();
      await page.getByRole('textbox', { name: 'Approved by (body or officer)' }).fill('CUC Executive Committee');
      await page.getByRole('textbox', { name: 'Minute or letter number' }).fill('MIN 90/2026');
      await page.getByRole('textbox', { name: 'Date approved' }).fill(new Date(Date.now() - 86_400_000).toISOString().slice(0, 10));
      await shot(page, size, scheme, 'reporting');
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await button(page, 'Save the change').click();
      await expect(page.getByText('Saved. It applies from the next period.')).toBeVisible();
      expect(sent(requests, 'admin/reporting-policies')[0]).toMatchObject({ scope: 'cycle', cycle: 'monthly', key: 'due_rule', value: { type: 'days_after_end', days: 12 }, approval: { reference: 'MIN 90/2026' } });
      expect(sent(requests, 'admin/reporting-policies/preview')[0]).not.toHaveProperty('approval');
    });

    test(`departments and currencies ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockConsole(page);
      await page.goto('/admin/teams?tab=departments');
      await expect(page.getByText(/retired /)).toBeVisible();
      await expect(button(page, "Retire: President's Office")).toHaveCount(0);
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await shot(page, size, scheme, 'departments');
      await button(page, 'History: Youth Ministries').click();
      await expect(page.getByText('Name: Youth → Youth Ministries')).toBeVisible();
      await shot(page, size, scheme, 'department-history');
      await page.keyboard.press('Escape');
      await expect(page.getByRole('dialog')).toHaveCount(0);
      await button(page, 'Retire: Music').click();
      await page.getByRole('dialog').getByRole('button', { name: 'Retire', exact: true }).click();
      await expect(page.getByText('It still owns or receives these forms: music_q.')).toBeVisible();
      await shot(page, size, scheme, 'department-retire');

      await page.goto('/admin/reference');
      await expect(page.getByText('USh · 0 decimal places · default')).toBeVisible();
      await shot(page, size, scheme, 'currencies');
      await button(page, 'Edit UGX').click();
      await page.getByRole('dialog').getByRole('checkbox', { name: 'Default currency' }).click();
      await page.getByRole('dialog').getByRole('button', { name: 'Save', exact: true }).click();
      await expect(page.getByText('There must always be one default currency.', { exact: false })).toBeVisible();
      await shot(page, size, scheme, 'currency-edit');
      expect(sent(requests, 'admin/currencies/1')[0]).toMatchObject({ is_default: false, decimals: 0 });
    });

    test(`settings, their history and the roles ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      await mockConsole(page);
      await page.goto('/admin/settings?section=security');
      await expect(page.getByRole('checkbox', { name: 'Departmental Director' })).toBeChecked();
      await shot(page, size, scheme, 'settings-security');
      await button(page, 'History: Also ask these roles for the second sign-in step').click();
      await expect(page.getByText(/^Changed from — to departmental_director/)).toBeVisible();
      await shot(page, size, scheme, 'settings-history');
      await page.keyboard.press('Escape');
      await expect(page.getByRole('dialog')).toHaveCount(0);
      await page.goto('/admin/settings?section=privacy');
      await expect(page.getByRole('textbox', { name: 'Privacy notice (English)' })).toBeVisible();
      await shot(page, size, scheme, 'settings-privacy');
      expect(await sideways(page)).toBeLessThanOrEqual(0);
    });

    test(`deletion requests and asking to delete ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockConsole(page);
      await page.goto('/admin/deletion-requests');
      await expect(page.getByText('I have moved to another conference.')).toBeVisible();
      await shot(page, size, scheme, 'deletion-queue');
      await button(page, 'Refuse: Mary Nakato').click();
      const dialog = page.getByRole('dialog');
      await expect(dialog.getByRole('button', { name: 'Refuse', exact: true })).toBeDisabled();
      await dialog.getByRole('textbox', { name: 'Reason' }).fill('Hand over the church books first.');
      await shot(page, size, scheme, 'deletion-refuse');
      await dialog.getByRole('button', { name: 'Refuse', exact: true }).click();
      await expect(page.getByText('Request refused.')).toBeVisible();
      expect(sent(requests, 'admin/deletion-requests/7/refuse')[0]).toEqual({ note: 'Hand over the church books first.' });

      await page.goto('/profile?tab=security');
      await button(page, 'Ask to delete my account').click();
      await page.getByRole('dialog').getByRole('textbox', { name: 'Password' }).fill('wrong');
      await page.getByRole('dialog').getByRole('textbox', { name: 'Why do you want it deleted?' }).fill('I am retiring.');
      await page.getByRole('dialog').getByRole('button', { name: 'Send the request' }).click();
      await expect(page.getByRole('dialog').getByText('The password is wrong.').first()).toBeVisible();
      await page.getByRole('dialog').getByRole('textbox', { name: 'Password' }).fill('Secret123!');
      await shot(page, size, scheme, 'deletion-ask');
      await page.getByRole('dialog').getByRole('button', { name: 'Send the request' }).click();
      await expect(page.getByText(/^You asked for your account to be deleted/)).toBeVisible();
      await shot(page, size, scheme, 'profile-security');
      await button(page, 'Withdraw the request').click();
      await expect(button(page, 'Ask to delete my account')).toBeVisible();

      // A refused request says why (L263.4).
      await page.route('**/api/v1/me/deletion-request', (route) => route.request().method() === 'OPTIONS' ? route.fallback() : route.fulfill({
        status: 200, headers: { 'access-control-allow-origin': '*' }, contentType: 'application/json',
        body: JSON.stringify({ deletion_request: { id: 7, status: 'refused', requested_at: '2026-12-20T09:00:00+03:00', decided_at: '2026-12-22T09:00:00+03:00', note: 'Hand over the church books first.' } }),
      }));
      await page.reload();
      await expect(page.getByText('The reason given: Hand over the church books first.')).toBeVisible();
      await expect(page.getByText(/^Your request was refused on/)).toBeVisible();
      await expect(button(page, 'Ask to delete my account')).toBeVisible();
      await page.getByText('The reason given:', { exact: false }).scrollIntoViewIfNeeded();
      await shot(page, size, scheme, 'deletion-refused');
    });

    test(`the public pages ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockConsole(page, false);
      await page.goto('/login');
      await button(page, 'Help').click();
      await expect(page.getByRole('link', { name: '+256 700 111222' })).toBeVisible();
      await shot(page, size, scheme, 'login-help');
      await page.keyboard.press('Escape');
      await expect(page.getByRole('dialog')).toHaveCount(0);
      await page.getByRole('link', { name: 'Privacy notice' }).click();
      await expect(page.getByText('The privacy notice will be published here.')).toBeVisible();
      await shot(page, size, scheme, 'privacy');

      await page.goto('/register');
      await page.getByRole('textbox', { name: 'Full name' }).fill('Grace Auma');
      await page.getByRole('textbox', { name: /Phone/ }).fill('+256 700 123456');
      await page.getByRole('textbox', { name: 'Email' }).fill('grace@example.test');
      await page.getByRole('textbox', { name: /^Password/ }).fill('Secret123!x');
      await page.getByRole('textbox', { name: /Confirm/ }).fill('Secret123!x');
      const wide = Number(size) >= 768;
      const pick = async (label: string, option: string) => {
        if (wide) {
          await page.getByRole('combobox', { name: label }).click();
          await page.getByRole('option', { name: option, exact: true }).click();
        } else {
          await page.getByRole('button', { name: new RegExp(`^${label}: `) }).click();
          await page.getByRole('button', { name: option, exact: true }).click();
        }
      };
      await pick('Role', 'Church Treasurer');
      await choose(page, 'Position', 'Assistant Treasurer');
      await pick('Zone', 'Central Kampala Zone');
      await pick('District', 'Makerere');
      await pick('Church', 'Kikoni');
      await page.getByRole('checkbox').last().click();
      await shot(page, size, scheme, 'register');
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await button(page, 'Submit registration').click();
      await expect.poll(() => sent(requests, 'auth/register')[0]).toMatchObject({ position: 'assistant_treasurer', zone_id: 1, district_id: 7, church_id: 90, claims_zone_leadership: false });
    });
  }
});
