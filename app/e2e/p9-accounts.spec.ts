import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { mockAccounts } from './p9-accounts-mocks';
import { API, mockP8 } from './p8-mocks';

/**
 * Phase 9: accounts, postings, edit requests and the officers' account-changes feed, with a mocked API.
 * Skipped in the default e2e run.
 *   P9_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8179 npx playwright test e2e/p9-accounts.spec.ts --project=desktop
 */
const ENABLED = !!process.env.P9_SHOTS;
const OUT = process.env.P9_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p9');
const LOOKS = (['1440', '390'] as const).flatMap((size) => (['light', 'dark'] as const).map((scheme) => ({ size, scheme })));

const shot = async (page: Page, size: string, scheme: string, name: string) => {
  await page.waitForTimeout(500);
  await page.screenshot({ path: path.join(OUT, `${name}-${size}-${scheme}.png`) });
};
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true });
const sent = (requests: { method: string; path: string; body: unknown }[], p: string) =>
  requests.filter((r) => r.method !== 'GET' && r.path === p).map((r) => r.body as Record<string, unknown>);

/** A choice of the searchable list: typed and listed on a wide screen, a sheet on a phone. */
async function pick(page: Page, label: string, option: string) {
  if ((page.viewportSize()?.width ?? 0) >= 768) {
    await page.getByRole('combobox', { name: label }).click();
    await page.getByRole('option', { name: option, exact: true }).click();
    return;
  }
  await page.getByRole('button', { name: new RegExp(`^${label.replace(/[()]/g, '\\$&')}: `) }).click();
  await page.getByRole('button', { name: option, exact: true }).click();
}

test.describe('p9 accounts and postings', () => {
  test.skip(!ENABLED, 'set P9_SHOTS=1');
  test.setTimeout(600_000);

  for (const { size, scheme } of LOOKS) {
    const look = async (page: Page) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1300 : 1600 });
      await page.emulateMedia({ colorScheme: scheme });
    };

    test(`users and the person ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockAccounts(page);
      await page.goto('/admin/users');
      await expect(page.getByText('Page 1 of 3 (61)')).toBeVisible();
      await expect(page.getByText('Locked', { exact: true })).toBeVisible();
      await expect(page.getByText(/^Suspended until /)).toBeVisible();
      await shot(page, size, scheme, 'users');
      await button(page, 'More filters').click();
      await shot(page, size, scheme, 'users-filters');
      await button(page, 'Next').click();
      await expect.poll(() => requests.some((r) => r.path === 'admin/users' && r.search.includes('page=2'))).toBe(true);

      await page.getByRole('link', { name: 'Pr. Ann Nambi' }).click();
      await expect(page.getByText('8 recovery codes left')).toBeVisible();
      await expect(page.getByText(/^Sign-in is locked until /)).toBeVisible();
      await shot(page, size, scheme, 'user');
      await button(page, 'Unlock').click();
      await expect(page.getByText('Unlocked.')).toBeVisible();
      await button(page, 'Sign out everywhere').click();
      await page.getByRole('dialog').getByRole('button', { name: 'Sign out everywhere' }).click();
      await expect(page.getByText('Signed out everywhere.')).toBeVisible();

      await button(page, 'Suspend').click();
      const dialog = page.getByRole('dialog');
      await expect(dialog.getByText('Reports not yet sent from their phone are lost.', { exact: false })).toBeVisible();
      await expect(dialog.getByRole('button', { name: 'Suspend', exact: true })).toBeDisabled();
      const until = new Date(Date.now() + 30 * 86_400_000).toISOString().slice(0, 10);
      await dialog.getByRole('textbox', { name: 'Suspended until (last day)' }).fill(until);
      await dialog.getByRole('textbox', { name: 'Reason' }).fill('On study leave');
      await shot(page, size, scheme, 'user-suspend');
      await dialog.getByRole('button', { name: 'Suspend', exact: true }).click();
      await expect(page.getByText('Suspended.', { exact: true })).toBeVisible();
      expect(sent(requests, 'admin/users/44/suspend')[0]).toEqual({ until, reason: 'On study leave' });
    });

    test(`new account through the cascade ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockAccounts(page);
      await page.goto('/admin/users?new=1');
      await expect(page).toHaveURL(/\/admin\/users\/new$/);
      await page.getByRole('textbox', { name: 'Full name' }).fill('Grace Auma');
      await page.getByRole('textbox', { name: 'Email' }).fill('grace@example.test');
      await pick(page, 'Role', 'District Pastor');
      await pick(page, 'Zone / Station', 'Central Kampala Zone');
      await pick(page, 'District', 'Makerere');
      // 409 posting_warnings: nothing is saved until confirmed (D31)
      await button(page, 'Create').click();
      await expect(page.getByText('This post already has the usual number of holders.')).toBeVisible();
      await shot(page, size, scheme, 'user-new-warning');
      await button(page, 'Confirm and save').click();
      await expect(page.getByText('Kampala-4821-qzr')).toBeVisible();
      expect(sent(requests, 'admin/users')[1]).toMatchObject({ role: 'district_pastor', district_id: 7, acknowledge_warnings: true });
      await page.goto('/admin/users/new');
      await page.getByRole('textbox', { name: 'Full name' }).fill('Grace Auma');
      await page.getByRole('textbox', { name: 'Email' }).fill('grace@example.test');
      await pick(page, 'Role', 'Church Treasurer');
      await expect(button(page, 'Create')).toBeDisabled();
      await pick(page, 'Zone / Station', 'Central Kampala Zone');
      await pick(page, 'District', 'Makerere');
      await pick(page, 'Church', 'Kikoni');
      await shot(page, size, scheme, 'user-new-treasurer');
      await button(page, 'Create').click();
      await expect(page.getByText('Kampala-4821-qzr')).toBeVisible();
      expect(sent(requests, 'admin/users')[2]).toMatchObject({ role: 'church_treasurer', position: 'church_treasurer', zone_id: 1, district_id: 7, church_id: 90 });
      await page.getByRole('dialog').getByRole('button', { name: 'Close' }).last().click();
      await expect(page).toHaveURL(/\/admin\/users\/31$/);
    });

    test(`postings ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockAccounts(page);
      await page.goto('/admin/postings');
      await expect(page.getByText('No one holds this post.').first()).toBeVisible();
      await expect(page.getByText('Mary Nakato · Suspended')).toBeVisible();
      await shot(page, size, scheme, 'postings-to-fix');
      await page.getByRole('tab', { name: 'All' }).click();
      await expect(page.getByText('61 postings')).toBeVisible();
      await shot(page, size, scheme, 'postings-all');
      await button(page, 'Transfer Pr. John Ssali').click();
      const dialog = page.getByRole('dialog');
      await dialog.getByRole('textbox', { name: 'Who takes over' }).fill('Ann');
      await dialog.getByRole('button', { name: /Pr\. Ann Nambi/ }).click();
      await dialog.getByRole('button', { name: 'Transfer', exact: true }).click();
      await expect(dialog.getByRole('button', { name: 'Confirm and save' })).toBeVisible();
      await shot(page, size, scheme, 'postings-transfer');
      await dialog.getByRole('button', { name: 'Confirm and save' }).click();
      await expect(page.getByText('Posting transferred.')).toBeVisible();
      expect(sent(requests, 'admin/postings/transfer').pop()).toMatchObject({ posting_id: 1, to_user_id: 44, position: 'district_pastor', acknowledge_warnings: true });
    });

    test(`edit requests ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockAccounts(page);
      await page.goto('/admin/edit-requests');
      await expect(page.getByText(/^Pr\. John Ssali asked on /)).toBeVisible();
      await shot(page, size, scheme, 'edit-requests');
      await button(page, 'Grant').click();
      const dialog = page.getByRole('dialog');
      await dialog.getByRole('textbox', { name: 'Hours' }).fill('169');
      await expect(dialog.getByRole('button', { name: 'Grant', exact: true })).toBeDisabled();
      await dialog.getByRole('textbox', { name: 'Hours' }).fill('48');
      await shot(page, size, scheme, 'edit-requests-grant');
      await dialog.getByRole('button', { name: 'Grant', exact: true }).click();
      await expect(page.getByText('Granted.', { exact: true })).toBeVisible();
      expect(sent(requests, 'admin/edit-requests/1/grant')[0]).toEqual({ hours: 48 });
      await page.getByRole('radio', { name: 'Open now' }).click();
      await button(page, 'End now').click();
      await page.getByRole('dialog').getByRole('button', { name: 'End now' }).click();
      await expect(page.getByText('Grant ended.')).toBeVisible();
    });

    test(`officers' account changes ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      await mockAccounts(page, 'officer');
      await page.goto('/staff');
      await page.getByRole('tab', { name: 'Account changes' }).click();
      await expect(page.getByText('Password reset', { exact: true })).toBeVisible();
      await expect(page.getByText(/^By system owner Sam Owner on /)).toBeVisible();
      await expect(page.getByText(/^By Sam Owner at the server console on /)).toBeVisible();
      await expect(page.getByText('Account reactivated', { exact: true })).toBeVisible();
      await shot(page, size, scheme, 'account-changes');
    });

    test(`registration reject and teams picker ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { requests } = await mockAccounts(page);
      await page.goto('/admin/approvals');
      await button(page, 'Reject').click();
      const dialog = page.getByRole('dialog');
      await expect(dialog.getByRole('button', { name: 'Reject', exact: true })).toBeDisabled();
      await dialog.getByRole('textbox', { name: 'Reason' }).fill('Not a pastor of this conference.');
      await shot(page, size, scheme, 'registration-reject');
      await dialog.getByRole('button', { name: 'Reject', exact: true }).click();
      await expect.poll(() => sent(requests, 'registrations/90/reject')[0]).toEqual({ reason: 'Not a pastor of this conference.' });

      await page.goto('/admin/teams');
      await button(page, 'Members: Youth Ministries').click();
      const members = page.getByRole('dialog');
      await members.getByRole('textbox', { name: 'Add member' }).fill('Ann');
      await members.getByRole('button', { name: /Pr\. Ann Nambi/ }).click();
      await shot(page, size, scheme, 'teams-member');
      await members.getByRole('button', { name: 'Add member', exact: true }).click();
      await expect.poll(() => sent(requests, 'admin/departments/4/members')[0]).toEqual({ user_id: 44 });
    });
  }

  test('a privileged account is read-only apart from sign-out and unlock (L256.6)', async ({ page }) => {
    await mockAccounts(page);
    await page.goto('/admin/users/70');
    await expect(page.getByText('Only the system owners can change this account.', { exact: false })).toBeVisible();
    await expect(button(page, 'Sign out everywhere')).toBeVisible();
    for (const name of ['Edit details', 'Reset password', 'Suspend', 'Deactivate', 'Reset second step', 'Change posting']) {
      await expect(button(page, name)).toHaveCount(0);
    }
  });

  test('a suspended account is refused with its date and the device is emptied', async ({ page }) => {
    await mockP8(page);
    await page.route(`${API}/auth/login`, (route) => route.request().method() === 'OPTIONS' ? route.fallback() : route.fulfill({
      status: 403, headers: { 'access-control-allow-origin': '*' }, contentType: 'application/json',
      body: JSON.stringify({ error: { code: 'account_suspended', message: 'x', details: { until: '2027-01-15' } } }),
    }));
    await page.goto('/dashboard');
    await expect(page.getByText('Membership').first()).toBeVisible();
    const mine = () => page.evaluate(() => Object.keys(window.localStorage).filter((k) => k.startsWith('offline:u1:')).length);
    await expect.poll(mine).toBeGreaterThan(0);
    // The token goes (another tab's sign-out), the person's stored data stays, then the sign-in is refused.
    await page.evaluate(() => window.localStorage.removeItem('auth.token'));
    await page.context().addInitScript(() => window.localStorage.removeItem('auth.token'));
    await page.goto('/login');
    await page.getByRole('textbox', { name: 'Email or phone' }).fill('president@example.test');
    await page.getByLabel('Password', { exact: true }).fill('secret123');
    await button(page, 'Sign in').click();
    await expect(page.getByText(/This account is suspended until .*2027/)).toBeVisible();
    await expect.poll(mine).toBe(0);
    await shot(page, '1440', 'light', 'signin-suspended');
  });

  test('a suspension met while asking for an emailed code empties the device too (L262)', async ({ page }) => {
    await mockP8(page);
    const refuse = (path: string, status: number, data: unknown) => page.route(`${API}/${path}`, (route) => route.request().method() === 'OPTIONS' ? route.fallback() : route.fulfill({
      status, headers: { 'access-control-allow-origin': '*' }, contentType: 'application/json', body: JSON.stringify(data),
    }));
    await refuse('auth/login', 200, { second_step: { challenge: 'c', expires_at: '2099-01-01T00:00:00Z', methods: ['totp', 'email'], email_hint: 'p\u2022\u2022\u2022@e\u2022\u2022\u2022.test', attempts_left: 5 } });
    await refuse('auth/second-step/email', 403, { error: { code: 'account_suspended', message: 'x', details: { until: '2027-01-15' } } });
    await page.goto('/dashboard');
    await expect(page.getByText('Membership').first()).toBeVisible();
    const mine = () => page.evaluate(() => Object.keys(window.localStorage).filter((k) => k.startsWith('offline:u1:')).length);
    await expect.poll(mine).toBeGreaterThan(0);
    await page.evaluate(() => window.localStorage.removeItem('auth.token'));
    await page.context().addInitScript(() => window.localStorage.removeItem('auth.token'));
    await page.goto('/login');
    await page.getByRole('textbox', { name: 'Email or phone' }).fill('president@example.test');
    await page.getByLabel('Password', { exact: true }).fill('secret123');
    await button(page, 'Sign in').click();
    await button(page, 'Email me a code').click();
    await expect.poll(mine).toBe(0);
  });

  for (const { size, scheme } of LOOKS) {
    test(`delegation form and a station in the cascade ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1100 : 1400 });
      await page.emulateMedia({ colorScheme: scheme });
      const { requests } = await mockAccounts(page);
      const json = (data: unknown) => (route: import('@playwright/test').Route) => route.request().method() === 'OPTIONS' ? route.fallback() : route.fulfill({
        status: 200, headers: { 'access-control-allow-origin': '*' }, contentType: 'application/json', body: JSON.stringify(data),
      });
      await page.route(`${API}/directory/org`, json({ zones: [
        { id: 1, code: 'CKZ', name: 'Central Kampala Zone', type: 'zone', districts: [{ id: 7, name: 'Makerere' }] },
        { id: 9, code: 'KS', name: 'Bombo', type: 'station', districts: [{ id: 11, name: 'Bombo Barracks' }] },
      ] }));
      await page.route(`${API}/design/forms`, json({ data: [{ key: 'church_monthly', name: 'Church monthly report', cycle: 'monthly', published_version: 1 }] }));

      await page.route(/\/admin\/users\?.*role=(president|executive_secretary|executive_treasurer)/, (route) => route.request().method() === 'OPTIONS' ? route.fallback() : json({
        data: route.request().url().includes('role=president') ? [{ id: 2, name: 'Pr. Paul President', status: 'approved' }] : [], current_page: 1, last_page: 1, total: 1,
      })(route));

      await page.goto('/admin/teams?tab=delegations');
      await pick(page, 'Zone / Station', 'Bombo \u00b7 Station');
      await pick(page, 'District', 'Bombo Barracks');
      await pick(page, 'Form (leave empty for all forms)', 'Church monthly report (church_monthly)');
      await page.getByRole('textbox', { name: 'Expires on' }).fill('2099-01-31');
      await page.getByRole('textbox', { name: /^Delegate/ }).fill('Ann');
      await page.getByRole('button', { name: /Pr\. Ann Nambi/ }).first().click();
      await shot(page, size, scheme, 'teams-delegation');
      await button(page, 'Pr. Paul President').click();
      await button(page, 'Grant').click();
      await expect.poll(() => sent(requests, 'admin/delegations')[0]).toMatchObject({ scope_type: 'district', scope_id: 11, form_key: 'church_monthly', expires_on: '2099-01-31' });

      await page.goto('/admin/users/new');
      await pick(page, 'Role', 'District Pastor');
      await page.getByRole(size === '1440' ? 'combobox' : 'button', { name: size === '1440' ? 'Zone / Station' : /^Zone \/ Station: / }).click();
      await expect(page.getByText('Bombo \u00b7 Station')).toBeVisible();
      await shot(page, size, scheme, 'cascade-station');
    });
  }
});
