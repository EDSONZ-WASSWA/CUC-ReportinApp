// Throwaway churches-screen screenshots — NOT part of app/e2e.
// Expo web on :8090, API on :8020 (localStorage cuc_api_base override).
import { chromium } from '../app/node_modules/@playwright/test/index.mjs';

const WEB = 'http://localhost:8090';
const API = 'http://127.0.0.1:8020/api/v1';
const OUT = 'D:\\CUC App\\CUCReporting_App\\tmp-shots\\';

async function login(page, email, password) {
  await page.goto(`${WEB}/login`, { waitUntil: 'domcontentloaded' });
  const idBox = page.locator('input').first();
  await idBox.waitFor({ state: 'visible', timeout: 120_000 });
  await idBox.click();
  await idBox.pressSequentially(email, { delay: 15 });
  const pwBox = page.locator('input[type="password"]');
  await pwBox.click();
  await pwBox.pressSequentially(password, { delay: 15 });
  await page.getByRole('button', { name: 'Sign in' }).click();
  await page.waitForFunction(() => !!window.localStorage.getItem('cuc.auth.token'), undefined, { timeout: 120_000 });
  await page.waitForTimeout(4000);
}

const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1440, height: 1200 } });
await ctx.addInitScript((apiBase) => { window.localStorage.setItem('cuc_api_base', apiBase); }, API);
const page = await ctx.newPage();
const logs = [];
page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) logs.push(`[${m.type()}] ${m.text()}`); });
page.on('pageerror', (e) => logs.push(`[pageerror] ${e.message}`));

try {
  await login(page, 'conference.admin@example.test', 'Phase1-Throwaway1');

  // Churches: pick CKZ zone then Masuliita.
  await page.goto(`${WEB}/churches`, { waitUntil: 'domcontentloaded' });
  await page.getByText('Central Kampala Zone', { exact: true }).click({ timeout: 60_000 });
  await page.getByText('Masuliita', { exact: true }).click({ timeout: 30_000 });
  await page.waitForFunction(() => /churches$/i.test(document.body.innerText) || document.body.innerText.includes('KATIKAMU'), undefined, { timeout: 120_000 });
  await page.waitForTimeout(2000);
  await page.screenshot({ path: `${OUT}churches-masuliita-1440.png` });
  console.log('=== churches-masuliita-1440.png saved');

  // Search filter.
  await page.locator('input[placeholder*="church" i], input[placeholder*="Church"]').last().fill('light');
  await page.waitForTimeout(1200);
  await page.screenshot({ path: `${OUT}churches-search-1440.png` });
  console.log('=== churches-search-1440.png saved');
  await page.locator('input[placeholder*="church" i]').last().fill('');

  // Edit modal with district selector: open first church.
  await page.getByText('KATIKAMU LIGHT', { exact: true }).first().click({ timeout: 30_000 });
  await page.waitForTimeout(2000);
  await page.screenshot({ path: `${OUT}churches-edit-modal-1440.png` });
  console.log('=== churches-edit-modal-1440.png saved');
  await page.keyboard.press('Escape');
  await page.waitForTimeout(800);

  // Admin landing: reference card with the new chip.
  await page.goto(`${WEB}/admin`, { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => document.body.innerText.includes('Administration'), undefined, { timeout: 120_000 });
  await page.waitForTimeout(2000);
  await page.screenshot({ path: `${OUT}admin-landing-churches-1440.png` });
  console.log('=== admin-landing-churches-1440.png saved');
} catch (e) {
  console.log(`FAILED: ${e.message}`);
  await page.screenshot({ path: `${OUT}churches-fail.png` }).catch(() => {});
}
console.log('--- console ---');
console.log(logs.length ? logs.join('\n') : '(clean)');
await ctx.close();
await browser.close();
