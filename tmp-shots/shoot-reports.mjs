// Throwaway Reports screenshot script — NOT part of app/e2e.
// Usage: node shoot-reports.mjs [filter]   (expects Expo web on :8083, API on :8011)
import { chromium } from '../app/node_modules/@playwright/test/index.mjs';

const WEB = 'http://localhost:8083';
const API = 'http://127.0.0.1:8011/api/v1';
const OUT = 'D:/CUC App/CUCReporting_App/tmp-shots/';
const ADMIN = ['conference.admin@example.test', 'Phase1-Throwaway1'];
const DEPT = ['smoke.dept@example.test', 'R5b-Smoke1'];

async function login(page, [email, password]) {
  await page.goto(`${WEB}/login`, { waitUntil: 'domcontentloaded' });
  const idBox = page.locator('input').first();
  await idBox.waitFor({ state: 'visible', timeout: 120_000 });
  await idBox.click();
  await idBox.pressSequentially(email, { delay: 10 });
  const pwBox = page.locator('input[type="password"]');
  await pwBox.click();
  await pwBox.pressSequentially(password, { delay: 10 });
  await page.getByRole('button', { name: 'Sign in' }).click();
  await page.waitForFunction(() => !!window.localStorage.getItem('cuc.auth.token'), undefined, { timeout: 90_000 });
  await page.waitForTimeout(2500);
}

async function setTheme(btn, page, label) {
  for (let i = 0; i < 3 && !(await btn.getAttribute('aria-label'))?.endsWith(label); i++) {
    await btn.click();
    await page.waitForTimeout(1200);
  }
}

const all = [
  { name: 'reports-admin-dark-1440', user: ADMIN, width: 1440, height: 1240, scheme: 'dark', district: 'Bunga Central', toggleDark: true },
  { name: 'reports-admin-light-1440', user: ADMIN, width: 1440, height: 1240, scheme: 'light', district: 'Bunga Central' },
  { name: 'reports-admin-dark-390', user: ADMIN, width: 390, height: 844, scheme: 'dark', district: 'Bunga Central', toggleDark: true },
  { name: 'reports-admin-dept-1440', user: ADMIN, width: 1440, height: 1240, scheme: 'dark', group: 'Department' },
  { name: 'reports-admin-list-1440', user: ADMIN, width: 1440, height: 1240, scheme: 'dark', group: 'List' },
  { name: 'reports-dept-dark-1440', user: DEPT, width: 1440, height: 1240, scheme: 'dark', district: 'Bunga Central' },
  { name: 'reports-dept-light-390', user: DEPT, width: 390, height: 844, scheme: 'light', district: 'Bunga Central' },
];

const browser = await chromium.launch();
const only = process.argv[2];
for (const s of only ? all.filter((x) => x.name.includes(only)) : all) {
  const mobile = s.width < 600;
  const ctx = await browser.newContext({
    viewport: { width: s.width, height: s.height },
    colorScheme: s.scheme,
    ...(mobile ? { isMobile: true, hasTouch: true, deviceScaleFactor: 2 } : {}),
  });
  await ctx.addInitScript((api) => window.localStorage.setItem('cuc_api_base', api), API);
  const page = await ctx.newPage();
  page.setDefaultNavigationTimeout(240_000);
  const logs = [];
  page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) logs.push(`[${m.type()}] ${m.text()}`); });
  page.on('pageerror', (e) => logs.push(`[pageerror] ${e.message}`));
  try {
    await login(page, s.user);
    await page.goto(`${WEB}/reports`, { waitUntil: 'domcontentloaded' });
    await page.getByText('Group by').first().waitFor({ timeout: 90_000 });
    await page.getByText(/districts submitted|[0-9]+ reports?$|No reports found/).first().waitFor({ timeout: 120_000 });
    await page.waitForTimeout(1500);
    // The admin saved "light" server-side: cycle to dark for the shot, restored below.
    const themeBtn = page.getByRole('button', { name: /^Theme/ });
    if (s.toggleDark) await setTheme(themeBtn, page, 'Dark');
    else if (s.user === ADMIN) await setTheme(themeBtn, page, 'Light'); // keep the saved preference light
    if (s.group) {
      await page.getByRole('button', { name: s.group, exact: true }).click();
      await page.getByText(/districts submitted|[0-9]+ reports?$|No reports found/).first().waitFor({ timeout: 120_000 });
      await page.waitForTimeout(2500);
    }
    if (s.district) {
      const row = page.getByRole('button', { name: `Expand ${s.district}` });
      if (await row.count()) {
        await row.first().click();
        await page.getByText('District total').first().waitFor({ timeout: 30_000 }).catch(() => logs.push('[note] no church table'));
        await page.waitForTimeout(1500);
      } else logs.push(`[note] no expandable row for ${s.district}`);
    }
    const nested = await page.evaluate(() => document.querySelectorAll('button button').length);
    if (nested) logs.push(`[nested-buttons] ${nested}`);
    await page.screenshot({ path: `${OUT}${s.name}.png`, fullPage: true });
    console.log(`=== ${s.name} saved`);
    if (s.toggleDark) await setTheme(themeBtn, page, 'Light');
  } catch (e) {
    console.log(`=== ${s.name} FAILED: ${e.message}`);
    await page.screenshot({ path: `${OUT}${s.name}-fail.png` }).catch(() => {});
  }
  console.log(logs.length ? logs.join('\n') : '(console clean)');
  await ctx.close();
}
await browser.close();
