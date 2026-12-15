// Throwaway screenshot script — NOT part of app/e2e.
import { chromium } from '../app/node_modules/@playwright/test/index.mjs';

const WEB = 'http://127.0.0.1:8090';
const API = 'http://127.0.0.1:8020/api/v1';
const OUT = 'D:/CUC App/CUCReporting_App/tmp-shots/';

async function run() {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
  // Point the app at the dev API regardless of what the bundle baked in.
  await ctx.addInitScript((api) => window.localStorage.setItem('cuc_api_base', api), API);
  const page = await ctx.newPage();
  const logs = [];
  page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) logs.push(`[${m.type()}] ${m.text()}`); });
  page.on('pageerror', (e) => logs.push(`[pageerror] ${e.message}`));
  try {
    await page.goto(`${WEB}/login`, { waitUntil: 'domcontentloaded', timeout: 120_000 });
    const idBox = page.locator('input').first();
    await idBox.waitFor({ state: 'visible', timeout: 120_000 });
    await idBox.click();
    await idBox.pressSequentially('conference.admin@example.test', { delay: 15 });
    const pwBox = page.locator('input[type="password"]');
    await pwBox.click();
    await pwBox.pressSequentially('Phase1-Throwaway1', { delay: 15 });
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.waitForFunction(() => !!window.localStorage.getItem('cuc.auth.token'), undefined, { timeout: 120_000 });
    await page.waitForTimeout(4000);
    await page.goto(`${WEB}/admin/reference?tab=settings`, { waitUntil: 'domcontentloaded', timeout: 120_000 });
    await page.waitForTimeout(6000);
    await page.screenshot({ path: `${OUT}admin-settings-reminders.png`, fullPage: true });
    console.log('=== admin-settings-reminders.png saved');
  } catch (e) {
    console.log(`=== FAILED: ${e.message}`);
    await page.screenshot({ path: `${OUT}admin-settings-reminders-fail.png` }).catch(() => {});
  }
  console.log('--- console output ---');
  console.log(logs.length ? logs.join('\n') : '(clean)');
  await ctx.close();
  await browser.close();
}

run();
