// Throwaway dashboard screenshot script — NOT part of app/e2e.
// Usage: node shoot.mjs   (expects Expo web on :8081, API on :8000)
import { chromium } from '../app/node_modules/@playwright/test/index.mjs';
import fs from 'node:fs';

const WEB = 'http://localhost:8081';
const API = 'http://127.0.0.1:8000/api/v1';
const OUT = 'D:\\CUC App\\CUCReporting_App\\tmp-shots\\';

async function login(page, email, password) {
  await page.goto(`${WEB}/login`, { waitUntil: 'domcontentloaded' });
  const idBox = page.locator('input').first();
  await idBox.waitFor({ state: 'visible', timeout: 90_000 });
  await idBox.click();
  await idBox.pressSequentially(email, { delay: 15 });
  const pwBox = page.locator('input[type="password"]');
  await pwBox.click();
  await pwBox.pressSequentially(password, { delay: 15 });
  await page.getByRole('button', { name: 'Sign in' }).click();
  await page.waitForFunction(
    () => !!window.localStorage.getItem('cuc.auth.token'),
    undefined,
    { timeout: 90_000 },
  );
  await page.waitForTimeout(5000);
}

async function run() {
  const browser = await chromium.launch();
  const all = [
    { name: 'dashboard-admin-1280x1800-v2.png', email: 'conference.admin@example.test', pass: 'Phase1-Throwaway1', width: 1280, height: 1800 },
    { name: 'dashboard-admin-390x844-v2.png', email: 'conference.admin@example.test', pass: 'Phase1-Throwaway1', width: 390, height: 844 },
    { name: 'dashboard-pastor-390x844-v2.png', email: 'test.pastor@example.test', pass: 'Pastor-Test1', width: 390, height: 844 },
  ];
  const only = process.argv[2];
  const shots = only ? all.filter((s) => s.name.includes(only)) : all;
  for (const s of shots) {
    const mobile = s.width < 600;
    const ctx = await browser.newContext(
      mobile
        ? { viewport: { width: s.width, height: s.height }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 }
        : { viewport: { width: s.width, height: s.height } },
    );
    const page = await ctx.newPage();
    const logs = [];
    page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) logs.push(`[${m.type()}] ${m.text()}`); });
    page.on('pageerror', (e) => logs.push(`[pageerror] ${e.message}`));
    try {
      await login(page, s.email, s.pass);
      await page.waitForTimeout(5000);
      await page.screenshot({ path: `${OUT}${s.name}`, fullPage: true });
      console.log(`=== ${s.name} saved`);
    } catch (e) {
      console.log(`=== ${s.name} FAILED: ${e.message}`);
      await page.screenshot({ path: `${OUT}${s.name.replace('.png', '-fail.png')}` }).catch(() => {});
    }
    console.log(`--- console output for ${s.name} ---`);
    console.log(logs.length ? logs.join('\n') : '(clean)');
    await ctx.close();
  }
  await browser.close();
}
run();
