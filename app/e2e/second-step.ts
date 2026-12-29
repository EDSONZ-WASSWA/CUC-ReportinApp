import { expect, type APIRequestContext, type Page } from '@playwright/test';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

import { base32Bytes, STEP_SECONDS, stepAt, totp } from './totp';

/**
 * Sign-in for the specs that run against a real server, second step included (L238). The accounts that need it
 * are enrolled beforehand with `E2E_TOTP_SECRET` (default: the API suite's test-only secret).
 *
 * The server refuses a code from a step the account has used (`totp_last_step`), so the last step used for each
 * account is kept in its own file under `test-results/totp-steps/`, shared by workers, and a sign-in waits for a
 * later one.
 * Playwright empties that folder when a run starts, so a refused code is also tried again at the next step.
 */
const SECRET = process.env.E2E_TOTP_SECRET ?? 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
const MEMORY = path.resolve(__dirname, '../test-results/totp-steps');
const DEVICE_ID = 'cuc-e2e-real-api-device';
const TRIES = 3;

const fileOf = (account: string) => path.join(MEMORY, createHash('sha256').update(account).digest('hex'));
const lastStep = (file: string): number => (fs.existsSync(file) ? Number(fs.readFileSync(file, 'utf8')) : 0);

/** A code of a step this account has not used, waiting for one if need be. */
async function nextCode(identifier: string): Promise<string> {
  const account = identifier.trim().toLowerCase();
  const file = fileOf(account);
  const used = lastStep(file);
  while (stepAt(Date.now() / 1000) <= used) {
    await new Promise((done) => setTimeout(done, (used + 1) * STEP_SECONDS * 1000 - Date.now() + 500));
  }
  const step = stepAt(Date.now() / 1000);
  fs.mkdirSync(MEMORY, { recursive: true });
  // Written aside and renamed over, so another worker never reads half a file.
  const aside = `${file}.${process.pid}`;
  fs.writeFileSync(aside, String(step));
  fs.renameSync(aside, file);
  return totp(base32Bytes(SECRET), step);
}

const notEnrolled = (identifier: string) => `${identifier} must enrol a second step: enrol the e2e accounts with E2E_TOTP_SECRET first`;

const tokens = new Map<string, string>();

/**
 * A bearer token for `identifier`. A token this worker already has is used again while the server still takes
 * it, which saves waiting for a new code.
 */
export async function apiToken(request: APIRequestContext, api: string, identifier: string, password: string, deviceName: string, timeout = 300_000): Promise<string> {
  const key = `${api} ${identifier}`;
  const headers = { Accept: 'application/json' };
  const known = tokens.get(key);
  if (known) {
    const me = await request.get(`${api}/me`, { headers: { ...headers, Authorization: `Bearer ${known}` }, timeout });
    if (me.status() === 200) return known;
    tokens.delete(key);
  }
  const res = await request.post(`${api}/auth/login`, { data: { identifier, password, device_name: deviceName, device_id: DEVICE_ID }, headers, timeout });
  expect(res.status(), `sign-in ${identifier}`).toBe(200);
  let body = await res.json();
  if (body.second_step) {
    const challenge = body.second_step.challenge as string;
    for (let attempt = 1; ; attempt++) {
      const answer = await request.post(`${api}/auth/second-step`, { data: { challenge, method: 'totp', code: await nextCode(identifier), device_name: deviceName }, headers, timeout });
      body = await answer.json();
      if (answer.status() === 200) break;
      const replayed = answer.status() === 422 && body.error?.code === 'second_step_code_invalid';
      expect(replayed && attempt < TRIES, `second step ${identifier}: ${answer.status()} ${body.error?.code}`).toBe(true);
    }
  }
  expect(body.user?.second_step?.enrolment_required ?? false, notEnrolled(identifier)).toBe(false);
  tokens.set(key, body.token as string);
  return body.token as string;
}

const storedToken = (page: Page) => page.evaluate(() => window.localStorage.getItem('auth.token'));

/** Fills in the sign-in screen that is open, and the second step if it follows. Returns once a token is stored. */
export async function signInHere(page: Page, identifier: string, password: string): Promise<void> {
  // A sign-in screen left underneath by an earlier sign-in stays mounted, hidden: only the one on show counts.
  const name = page.getByLabel(/Email or phone/i).filter({ visible: true });
  // Metro can take more than 30 s to serve a cold web bundle.
  await name.waitFor({ state: 'visible', timeout: 90_000 });
  await name.fill(identifier);
  await page.getByLabel(/^Password/i).filter({ visible: true }).fill(password);
  await page.getByRole('button', { name: /^Sign in$/ }).filter({ visible: true }).click();

  const code = page.getByLabel('6-digit code');
  await expect.poll(async () => /\/second-step/.test(page.url()) || !!(await storedToken(page)), { timeout: 240_000 }).toBe(true);
  for (let attempt = 1; /\/second-step/.test(page.url()) && !(await storedToken(page)); attempt++) {
    expect(attempt, `second step ${identifier}: the code was refused`).toBeLessThanOrEqual(TRIES);
    await code.fill(await nextCode(identifier));
    await page.getByRole('button', { name: 'Verify and sign in' }).click();
    // A refused code is cleared from its box; an accepted one leaves a token.
    await expect.poll(async () => !!(await storedToken(page)) || (await code.inputValue().catch(() => null)) === '', { timeout: 120_000 }).toBe(true);
  }
  await expect.poll(async () => !!(await storedToken(page)), { timeout: 45_000 }).toBe(true);
  expect(page.url(), notEnrolled(identifier)).not.toContain('/enrol-second-step');
}

/** Signs in through the screens, whoever was signed in before. */
export async function uiSignIn(page: Page, identifier: string, password: string): Promise<void> {
  if (page.url().startsWith('http')) await page.evaluate(() => window.localStorage.removeItem('auth.token'));
  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  await signInHere(page, identifier, password);
}
