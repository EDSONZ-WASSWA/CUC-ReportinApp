import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { mockConsole } from './p9-console-mocks';

/**
 * Phase 9: the audit, security, system status and support log screens, and restore tests, with a mocked API.
 * Skipped by default.
 *   P9_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8179 npx playwright test e2e/p9-operations.spec.ts --project=desktop
 */
const ENABLED = !!process.env.P9_SHOTS;
const OUT = process.env.P9_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p9');
const LOOKS = (['1440', '390'] as const).flatMap((size) => (['light', 'dark'] as const).map((scheme) => ({ size, scheme })));

const shot = async (page: Page, size: string, scheme: string, name: string) => {
  await page.waitForTimeout(600);
  await page.screenshot({ path: path.join(OUT, `${name}-${size}-${scheme}.png`), fullPage: true });
};
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true });
type Seen = { method: string; path: string; search: string; body: unknown };
const sent = (requests: Seen[], p: string) => requests.filter((r) => r.method !== 'GET' && r.path === p).map((r) => r.body as Record<string, unknown>);
const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

/** A choice of a dropdown, on a wide screen or a phone. */
async function choose(page: Page, label: string, option: string) {
  await page.getByRole('button', { name: new RegExp(`^${label}: `) }).click();
  await page.getByRole('button', { name: option, exact: true }).last().click();
}

test.describe('p9 operations', () => {
  test.skip(!ENABLED, 'set P9_SHOTS=1');
  test.setTimeout(600_000);

  for (const { size, scheme } of LOOKS) {
    const look = async (page: Page) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1400 : 1600 });
      await page.emulateMedia({ colorScheme: scheme });
    };

    test(`audit log ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockConsole(page);
      await page.goto('/admin/system?tab=audit');
      await expect(page).toHaveURL(/\/admin\/audit$/);
      await expect(page.getByText('Report returned')).toBeVisible();
      await expect(page.getByText('(note hidden)')).toBeVisible();
      await expect(page.getByText('Role given')).toBeVisible();
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await shot(page, size, scheme, 'audit');

      await page.getByRole('button', { name: /^Report returned, Ivy Admin/ }).click();
      await expect(page.getByRole('dialog').getByText('(note hidden)')).toBeVisible();
      await shot(page, size, scheme, 'audit-detail');
      await page.keyboard.press('Escape');
      await expect(page.getByRole('dialog')).toHaveCount(0);

      await page.getByRole('textbox', { name: 'IP address' }).fill('102.134.10.7');
      await page.getByRole('textbox', { name: 'From' }).fill('2026-12-01');
      await page.getByRole('textbox', { name: 'To' }).fill('2026-12-01');
      await expect.poll(() => requests.some((r) => r.path === 'admin/audit-logs' && r.search.includes('from=2026-12-01&to=2026-12-01'))).toBe(true);
      await button(page, 'Export to Excel').click();
      await expect.poll(() => requests.find((r) => r.path === 'admin/audit-logs/export.xlsx')?.search).toContain('ip=102.134.10.7');
    });

    test(`security page ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      await mockConsole(page);
      await page.goto('/admin/security');
      await expect(page.getByText(/^24 failed sign-ins from 41\.210\.1\.9/)).toBeVisible();
      await expect(page.getByText(/^Mary Nakato signed in from 4 new devices/)).toBeVisible();
      await expect(page.getByText('Signed in from a new device')).toBeVisible();
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await shot(page, size, scheme, 'security-events');
      await page.getByRole('radio', { name: 'Sign-in settings' }).click();
      await expect(page.getByRole('checkbox', { name: 'Departmental Director' })).toBeChecked();
      await shot(page, size, scheme, 'security-settings');
      await page.getByRole('radio', { name: 'Roles' }).click();
      await expect(page.getByText('The second step is required.')).toBeVisible();
      await expect(page.getByText('Fill zone reports, View zone reports, Export reports')).toBeVisible();
      await shot(page, size, scheme, 'security-roles');
      await page.getByRole('radio', { name: 'Investigations' }).click();
      await expect(page.getByText('No investigations.')).toBeVisible();
      await button(page, 'New investigation').click();
      await expect(page).toHaveURL(/\/admin\/support\/new\?category=security/);
      await expect(page.getByRole('button', { name: 'Category: Security' }).or(page.getByRole('combobox', { name: 'Category' }))).toBeVisible();
    });

    test(`system status ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockConsole(page);
      await page.goto('/admin/status');
      await expect(page.getByText(/^The scheduled tasks are not running/)).toBeVisible();
      await expect(page.getByText('1 database update has not been applied.')).toBeVisible();
      await expect(page.getByText('backup:run')).toBeVisible();
      await expect(page.getByText('Never run')).toBeVisible();
      await expect(page.getByText('Database size: 50.0 MB')).toBeVisible();
      await button(page, 'Send a test email').click();
      await expect(page.getByText(/^Sent to i/)).toBeVisible();
      expect(sent(requests, 'admin/system/mail-test')).toHaveLength(1);
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await shot(page, size, scheme, 'status');
    });

    test(`support log ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockConsole(page);
      await page.goto('/admin');
      await page.getByRole('link', { name: /2 support issues are open/ }).click();
      await expect(page).toHaveURL(/\/admin\/support$/);
      await expect(page.getByText('Upload stops at half')).toBeVisible();
      await shot(page, size, scheme, 'support');

      await button(page, 'Cannot sign in on the new phone').click();
      await expect(page.getByText("Do not copy report figures or members' names here.")).toBeVisible();
      await expect(page.getByText('Sign-in and security: Mary Nakato')).toBeVisible();
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await shot(page, size, scheme, 'support-issue');

      await page.goto('/admin/support/new');
      await expect(button(page, 'Open the issue')).toBeDisabled();
      await page.getByRole('textbox', { name: 'Title' }).fill('Treasurer cannot send');
      await page.getByRole('textbox', { name: 'Reported by (no account)' }).fill('Elder Kato');
      await shot(page, size, scheme, 'support-new');
      await button(page, 'Open the issue').click();
      await expect(page).toHaveURL(/\/admin\/support\/13/);
      expect(sent(requests, 'admin/support-issues')[0]).toEqual({ title: 'Treasurer cannot send', category: 'sign_in', reporter_name: 'Elder Kato' });
    });

    test(`the send gate's monthly forms ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockConsole(page);
      await page.goto('/admin/reporting');
      await choose(page, 'Cycle', 'Quarterly');
      await choose(page, 'Rule', 'Monthly reports waited for');
      await expect(page.getByRole('checkbox', { name: 'Church monthly report' })).toBeChecked();
      await expect(page.getByRole('checkbox', { name: 'District monthly report' })).not.toBeChecked();
      await page.getByRole('checkbox', { name: 'District monthly report' }).click();
      await button(page, 'Preview').click();
      await expect(button(page, 'Save the change')).toBeDisabled();
      await page.getByRole('textbox', { name: 'Approved by (body or officer)' }).fill('CUC Executive Committee');
      await page.getByRole('textbox', { name: 'Minute or letter number' }).fill('MIN 91/2026');
      await page.getByRole('textbox', { name: 'Date approved' }).fill(new Date(Date.now() - 86_400_000).toISOString().slice(0, 10));
      expect(await sideways(page)).toBeLessThanOrEqual(0);
      await shot(page, size, scheme, 'reporting-monthly');
      await button(page, 'Save the change').click();
      await expect(page.getByText('Saved. It applies from the next period.')).toBeVisible();
      expect(sent(requests, 'admin/reporting-policies')[0]).toMatchObject({
        scope: 'cycle', cycle: 'quarterly', key: 'send_gate_monthly_forms', value: ['church_monthly', 'district_monthly'], approval: { reference: 'MIN 91/2026' },
      });
    });

    test(`restore test, system owners only ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      await mockConsole(page);
      await page.goto('/admin/backups');
      await expect(page.getByText('cuc-backup-20261223-230000.sql.gz.enc')).toBeVisible();
      await expect(page.getByRole('button', { name: /^Record a restore test/ })).toHaveCount(0);

      // A system owner as seeded: system.portal and no backups.manage (L262.1).
      await page.unrouteAll();
      const { requests } = await mockConsole(page, true, {
        roles: ['system_owner'],
        permissions: ['audit.view', 'interventions.request', 'it_admins.manage', 'conferences.manage', 'demo.manage', 'system.portal', 'accounts.privileged.manage'],
      });
      await page.goto('/admin');
      // L263.1: the queue is theirs too, and leads to Backups.
      await expect(page.getByRole('link', { name: 'Backups', exact: true }).first()).toBeVisible();
      await shot(page, size, scheme, 'owner-console');
      await page.getByRole('link', { name: 'No restore has been tested in 90 days' }).click();
      await expect(page).toHaveURL(/\/admin\/backups$/);
      await expect(page.getByRole('button', { name: 'Back up now', exact: true })).toHaveCount(0);
      await page.getByRole('button', { name: /^Record a restore test cuc-backup-20261223/ }).click();
      const dialog = page.getByRole('dialog');
      await dialog.getByRole('textbox', { name: 'Notes' }).fill('Restored on the spare laptop.');
      await shot(page, size, scheme, 'restore-test');
      await dialog.getByRole('button', { name: 'Save', exact: true }).click();
      await expect(page.getByText('The restore test is recorded.')).toBeVisible();
      expect(sent(requests, 'backups/3/restore-tests')[0]).toMatchObject({ result: 'passed', notes: 'Restored on the spare laptop.' });
    });
  }
});
