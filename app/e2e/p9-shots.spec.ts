import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { mockInterventions } from './p9-intervention-mocks';
import { CODES, mockP9, SECRET } from './p9-mocks';

/**
 * Phase 9: the second sign-in step, enrolment, Profile security and the technical interventions, with a mocked API.
 * Skipped in the default e2e run.
 *   P9_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8179 npx playwright test e2e/p9-shots.spec.ts --project=desktop
 * Serve an `npx expo export --platform web` build at E2E_BASE_URL. Output: P9_SHOTS_DIR (default design/p9, gitignored).
 */
const ENABLED = !!process.env.P9_SHOTS;
const OUT = process.env.P9_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p9');
const LOOKS = (['1440', '390'] as const).flatMap((size) => (['light', 'dark'] as const).map((scheme) => ({ size, scheme })));

const shot = async (page: Page, size: string, scheme: string, name: string) => {
  await page.waitForTimeout(500);
  // The app scrolls inside the screen, so the window is made tall enough for the whole page.
  await page.screenshot({ path: path.join(OUT, `${name}-${size}-${scheme}.png`) });
};

async function signIn(page: Page) {
  await page.goto('/login');
  await page.getByRole('textbox', { name: 'Email or phone' }).fill('president@example.test');
  await page.getByLabel('Password', { exact: true }).fill('secret123');
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
}

const button = (page: Page, name: string | RegExp) => page.getByRole('button', { name, exact: typeof name === 'string' });
const sent = (requests: { path: string; body: unknown }[], p: string) => requests.filter((r) => r.path === p).map((r) => r.body as Record<string, unknown>);

test.describe('p9 sign-in and security', () => {
  test.skip(!ENABLED, 'set P9_SHOTS=1');
  test.setTimeout(600_000);

  for (const { size, scheme } of LOOKS) {
    const viewport = { width: Number(size), height: size === '1440' ? 1200 : 1400 };

    test(`second step ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.emulateMedia({ colorScheme: scheme });
      const { requests } = await mockP9(page, 'challenge');
      await signIn(page);
      await expect(page.getByText('Enter the 6-digit code from your authenticator app.')).toBeVisible();
      const login = sent(requests, 'auth/login')[0]!;
      expect(login.client).toBe('web');
      expect(login.device_id).toMatch(/^[0-9a-f]{32}$/);
      expect(await page.evaluate(() => window.localStorage.getItem('auth.token'))).toBeNull();
      await expect(page.getByLabel('6-digit code')).toHaveAttribute('autocomplete', 'one-time-code');
      await page.getByLabel('6-digit code').fill('000 000');
      await button(page, 'Verify and sign in').click();
      await expect(page.getByText('That code is not correct. 4 tries left.')).toBeVisible();
      await shot(page, size, scheme, 'second-step');
      await button(page, 'Email me a code').click();
      await expect(page.getByText('A code was sent to p•••@e•••.test.')).toBeVisible();
      await shot(page, size, scheme, 'second-step-email');
      await button(page, 'Use a recovery code').click();
      await page.getByLabel('Recovery code').fill(CODES[0]!.toLowerCase().replace('-', ''));
      await expect(page.getByLabel('Recovery code')).toHaveValue(CODES[0]!);
      await shot(page, size, scheme, 'second-step-recovery');
      await button(page, 'Verify and sign in').click();
      await expect(page).toHaveURL(/\/dashboard$/);
      expect(await page.evaluate(() => window.localStorage.getItem('auth.token'))).toBe('test-token');
      expect(sent(requests, 'auth/second-step').pop()).toMatchObject({ method: 'recovery', code: CODES[0] });
    });

    test(`enrolment ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.emulateMedia({ colorScheme: scheme });
      await mockP9(page, 'enrol');
      await signIn(page);
      await expect(page).toHaveURL(/\/enrol-second-step$/);
      // The restricted session cannot leave for the app.
      await shot(page, size, scheme, 'enrol-password');
      await page.getByLabel('Current password').fill('secret123');
      await button(page, 'Begin set-up').click();
      await expect(page.getByTestId('totp-secret')).toHaveText(SECRET.replace(/(.{4})(?=.)/g, '$1 '));
      await expect(page.getByRole('img', { name: 'QR code for your authenticator app' })).toBeVisible();
      await page.getByLabel('6-digit code').fill('123456');
      await shot(page, size, scheme, 'enrol-qr');
      await button(page, 'Confirm code').click();
      await expect(page.getByText(CODES[9]!)).toBeVisible();
      await expect(button(page, 'Continue')).toBeDisabled();
      await expect(button(page, 'Sign out')).toHaveCount(0);
      const download = page.waitForEvent('download');
      await button(page, 'Save codes').click();
      expect((await download).suggestedFilename()).toBe('recovery-codes.txt');
      await page.getByRole('checkbox', { name: 'I have saved them' }).click();
      await shot(page, size, scheme, 'enrol-codes');
      await button(page, 'Continue').click();
      await expect(page).toHaveURL(/\/dashboard$/);
    });

    test(`profile security ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize({ width: viewport.width, height: size === '1440' ? 1600 : 2000 });
      await page.emulateMedia({ colorScheme: scheme });
      const { requests } = await mockP9(page, 'signed-in');
      await page.goto('/profile?tab=security');
      await expect(page.getByText('8 recovery codes left')).toBeVisible();
      await expect(page.getByText('This device', { exact: true }).last()).toBeVisible();
      await expect(button(page, 'Turn off')).toHaveCount(0);
      await shot(page, size, scheme, 'profile-security');
      await button(page, 'New recovery codes').click();
      await page.getByLabel('Current password').last().fill('secret123');
      await page.getByLabel('6-digit code').fill('123456');
      await shot(page, size, scheme, 'profile-regenerate');
      await button(page, 'New recovery codes').last().click();
      await expect(page.getByText(CODES[0]!)).toBeVisible();
      await shot(page, size, scheme, 'profile-codes');
      await page.getByRole('checkbox', { name: 'I have saved them' }).click();
      await button(page, 'Continue').click();
      await expect(page.getByText(CODES[0]!)).toHaveCount(0);
      expect(sent(requests, 'me/second-step/recovery-codes')[0]).toEqual({ current_password: 'secret123', code: '123456' });
      await button(page, 'Sign out Tecno Camon 30').click();
      await shot(page, size, scheme, 'profile-signout-device');
      // The dialog's own button, not the profile's "Sign out" behind it.
      const confirm = page.getByRole('dialog').getByRole('button', { name: 'Sign out', exact: true });
      await confirm.click();
      await expect.poll(() => requests.some((r) => r.method === 'DELETE' && r.path === 'me/sessions/2')).toBe(true);
      await expect(confirm).toHaveCount(0);
      await button(page, 'Sign out all other devices').click();
      await confirm.click();
      await expect(page.getByText('Tecno Camon 30')).toHaveCount(0);
    });
  }

  test('the failure that locks says so at once, with no tries left (L258.2)', async ({ page }) => {
    await mockP9(page, 'challenge');
    await signIn(page);
    await page.getByLabel('6-digit code').fill('999999');
    await button(page, 'Verify and sign in').click();
    await expect(page.getByText(/Too many wrong codes. Wait 1[45] minutes/)).toBeVisible();
    await expect(page.getByText(/tries left|try left/)).toHaveCount(0);
  });

  test('a temporary password is changed before enrolling (D76 first)', async ({ page }) => {
    await mockP9(page, 'temporary');
    await signIn(page);
    await expect(page).toHaveURL(/\/change-password$/);
    await page.getByLabel('Temporary password').fill('secret123');
    await page.getByLabel('New password', { exact: true }).fill('newsecret1');
    await page.getByLabel('Confirm password').fill('newsecret1');
    await button(page, 'Save new password').click();
    await expect(page).toHaveURL(/\/enrol-second-step$/);
  });

  test('a role that is not required turns it on and off', async ({ page }) => {
    const { requests } = await mockP9(page, 'optional');
    await page.goto('/profile?tab=security');
    await button(page, 'Turn on').click();
    await page.getByLabel('Current password').last().fill('wrong-one');
    await button(page, 'Begin set-up').click();
    await expect(page.getByText('The password is not correct.')).toBeVisible();
    await page.getByLabel('Current password').last().fill('secret123');
    await button(page, 'Begin set-up').click();
    await page.getByLabel('6-digit code').fill('123456');
    await button(page, 'Confirm code').click();
    await page.getByRole('checkbox', { name: 'I have saved them' }).click();
    await button(page, 'Continue').click();
    await expect(page.getByText('8 recovery codes left')).toBeVisible();
    await button(page, 'Turn off').click();
    await page.getByLabel('Current password').last().fill('secret123');
    await page.getByLabel('Code from your app, or a recovery code').fill('123456');
    await button(page, 'Turn off').last().click();
    await expect(button(page, 'Turn on')).toBeVisible();
    expect(requests.find((r) => r.method === 'DELETE' && r.path === 'me/second-step')?.body).toEqual({ current_password: 'secret123', code: '123456' });
  });
});

test.describe('p9 interventions', () => {
  test.skip(!ENABLED, 'set P9_SHOTS=1');
  test.setTimeout(600_000);

  for (const { size, scheme } of LOOKS) {
    const viewport = { width: Number(size), height: size === '1440' ? 1400 : 2200 };

    test(`the IT admin's side ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.emulateMedia({ colorScheme: scheme });
      const { requests } = await mockInterventions(page, 'admin');
      await page.goto('/admin/interventions');
      await expect(page.getByText('My requests')).toBeVisible();
      await expect(button(page, 'Open report')).toHaveCount(1);
      await shot(page, size, scheme, 'access-mine');
      await page.getByLabel('Reference number').fill('CUC/DM');
      await button(page, 'Search').click();
      await expect(button(page, 'Ask for access to CUC/DM/2026/00042')).toBeVisible();
      expect(requests.filter((r) => r.path === 'admin/report-index').pop()?.search).toContain('reference=CUC%2FDM');
      await shot(page, size, scheme, 'access-search');
      await button(page, 'Ask for access to CUC/DM/2026/00042').click();
      await expect(button(page, 'Send request')).toBeDisabled();
      await page.getByLabel('Reason').last().fill('The total in section B prints wrongly.');
      await shot(page, size, scheme, 'access-request');
      await button(page, 'Send request').click();
      await expect(page.getByText('Request sent.')).toBeVisible();
      expect(requests.find((r) => r.method === 'POST' && r.path === 'interventions')?.body).toEqual({ submission_id: 812, reason: 'The total in section B prints wrongly.' });

      await button(page, 'Open report').click();
      await expect(page).toHaveURL(/\/admin\/interventions\/2$/);
      await expect(page.getByTestId('time-left')).toContainText(/2[23] h \d+ min left/);
      await expect(page.getByText('•••').first()).toBeVisible();
      await expect(button(page, 'Print')).toHaveCount(0);
      await expect(page.getByText(/\/v\/q8Zt/)).toHaveCount(0);
      await shot(page, size, scheme, 'access-view');
      // Printing from the browser gives an empty page.
      await page.emulateMedia({ media: 'print', colorScheme: scheme });
      await expect(page.getByText('•••').first()).toBeHidden();
      await page.emulateMedia({ media: 'screen', colorScheme: scheme });
      expect(requests.filter((r) => r.path === 'interventions/2/paper')).toHaveLength(1);
      expect(requests.some((r) => r.path.startsWith('submissions/'))).toBe(false);
    });

    test(`the recipient's side ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.emulateMedia({ colorScheme: scheme });
      const { requests } = await mockInterventions(page, 'recipient');
      await page.goto('/reports');
      await expect(page.getByText('1 request waits for your decision')).toBeVisible();
      await expect(page.getByText('1 grant is open on your reports')).toBeVisible();
      await shot(page, size, scheme, 'access-card');
      await page.getByText('1 request waits for your decision').click();
      await expect(page).toHaveURL(/\/access-requests$/);
      await expect(button(page, 'Approve')).toBeVisible();
      await shot(page, size, scheme, 'access-recipient');
      await button(page, 'See views').click();
      await expect(page.getByText('Paper view', { exact: false })).toBeVisible();
      await shot(page, size, scheme, 'access-views');
      await page.getByRole('dialog').getByRole('button', { name: 'Close', exact: true }).last().click();
      await expect(page.getByRole('dialog')).toHaveCount(0);

      await button(page, 'Approve').click();
      await expect(page.getByLabel('Hours')).toHaveValue('24');
      await page.getByLabel('Hours').fill('90');
      await expect(page.getByRole('dialog').getByRole('button', { name: 'Approve', exact: true })).toBeDisabled();
      await page.getByLabel('Hours').fill('8');
      await shot(page, size, scheme, 'access-approve');
      await page.getByRole('dialog').getByRole('button', { name: 'Approve', exact: true }).click();
      await expect.poll(() => requests.find((r) => r.path === 'interventions/1/approve')?.body).toEqual({ hours: 8 });
      await expect(page.getByRole('dialog')).toHaveCount(0);
    });

    test(`refusing and revoking ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.emulateMedia({ colorScheme: scheme });
      const { requests } = await mockInterventions(page, 'recipient');
      await page.goto('/access-requests?id=1');
      await button(page, 'Refuse').click();
      const confirm = page.getByRole('dialog').getByRole('button', { name: 'Refuse', exact: true });
      await expect(confirm).toBeDisabled();
      await page.getByLabel('Note').fill('Send a photo of the page instead.');
      await shot(page, size, scheme, 'access-refuse');
      await confirm.click();
      await expect.poll(() => requests.find((r) => r.path === 'interventions/1/refuse')?.body).toEqual({ note: 'Send a photo of the page instead.' });
      await expect(page.getByRole('dialog')).toHaveCount(0);
      await button(page, 'Revoke access').click();
      await page.getByRole('dialog').getByRole('button', { name: 'Revoke access', exact: true }).click();
      await expect.poll(() => requests.some((r) => r.path === 'interventions/2/revoke')).toBe(true);
    });
  }

  test('a revoke closes the open view, and no one else reaches these pages', async ({ page }) => {
    const { revoke } = await mockInterventions(page, 'admin');
    await page.clock.install();
    await page.goto('/admin/interventions/2');
    await expect(page.getByText('•••').first()).toBeVisible();
    revoke();
    await page.clock.runFor(31_000);
    await expect(page.getByText('Your access to this report has ended.')).toBeVisible();
    await expect(page.getByText('•••')).toHaveCount(0);
    await page.goto('/access-requests');
    await expect(page).toHaveURL(/\/admin$/); // the IT admin's Home is the console
  });

  test('the officer Home has the card only while requests wait, and an idle sign-out says so', async ({ page }) => {
    await mockInterventions(page, 'recipient', { empty: true });
    await page.goto('/dashboard');
    await expect(page.getByText('Membership').first()).toBeVisible();
    await expect(page.getByText('Access requests')).toHaveCount(0);
    await page.route('http://api.test/api/v1/reports/routed', (route) => route.fulfill({ status: 401, headers: { 'access-control-allow-origin': '*' }, contentType: 'application/json', body: JSON.stringify({ error: { code: 'session_expired', message: 'x', details: { reason: 'idle' } } }) }));
    await page.getByRole('link', { name: 'My Reports' }).first().click();
    await expect(page.getByText('You were signed out after a time without use.')).toBeVisible();
    await shot(page, '1440', 'light', 'signed-out-idle');
  });

  test('a sign-in that ran its whole lifetime is not called idle (L262.3)', async ({ page }) => {
    await mockInterventions(page, 'recipient', { empty: true });
    await page.goto('/dashboard');
    await expect(page.getByText('Membership').first()).toBeVisible();
    await page.route('http://api.test/api/v1/reports/routed', (route) => route.fulfill({ status: 401, headers: { 'access-control-allow-origin': '*' }, contentType: 'application/json', body: JSON.stringify({ error: { code: 'session_expired', message: 'x', details: { reason: 'absolute' } } }) }));
    await page.getByRole('link', { name: 'My Reports' }).first().click();
    await expect(page.getByText('Your session ended. Please sign in again.')).toBeVisible();
    await expect(page.getByText('after a time without use', { exact: false })).toHaveCount(0);
  });
});
