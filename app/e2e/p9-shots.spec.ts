import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { CODES, mockP9, SECRET } from './p9-mocks';

/**
 * Phase 9, part 2: the second sign-in step, enrolment, and Profile security, with a mocked API (no backend).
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
