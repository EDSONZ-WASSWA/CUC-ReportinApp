// Throwaway admin+profile screenshots — NOT part of app/e2e.
// Expects Expo web on :8083 and API on :8011 (localStorage cuc_api_base override).
import { chromium } from '../app/node_modules/@playwright/test/index.mjs';

const WEB = 'http://localhost:8083';
const API = 'http://127.0.0.1:8011/api/v1';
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

const jobs = [
  { name: 'admin-1440.png', email: 'conference.admin@example.test', pass: 'Phase1-Throwaway1', w: 1440, h: 1000, path: '/admin' },
  { name: 'admin-390.png', email: 'conference.admin@example.test', pass: 'Phase1-Throwaway1', w: 390, h: 844, path: '/admin' },
  { name: 'profile-1440.png', email: 'conference.admin@example.test', pass: 'Phase1-Throwaway1', w: 1440, h: 1000, path: '/profile' },
  { name: 'profile-390.png', email: 'conference.admin@example.test', pass: 'Phase1-Throwaway1', w: 390, h: 844, path: '/profile' },
  { name: 'profile-pastor-390.png', email: 'test.pastor@example.test', pass: 'Pastor-Test1', w: 390, h: 844, path: '/profile' },
  { name: 'profile-dark-1440.png', email: 'conference.admin@example.test', pass: 'Phase1-Throwaway1', w: 1440, h: 1000, path: '/profile', dark: true },
];

const only = process.argv[2];
const browser = await chromium.launch();
for (const s of jobs.filter((j) => !only || j.name.includes(only))) {
  const mobile = s.w < 600;
  const ctx = await browser.newContext(
    mobile
      ? { viewport: { width: s.w, height: s.h }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 }
      : { viewport: { width: s.w, height: s.h } },
  );
  await ctx.addInitScript((apiBase) => {
    window.localStorage.setItem('cuc_api_base', apiBase);
  }, API);
  const page = await ctx.newPage();
  const logs = [];
  page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) logs.push(`[${m.type()}] ${m.text()}`); });
  page.on('pageerror', (e) => logs.push(`[pageerror] ${e.message}`));
  try {
    await login(page, s.email, s.pass);
    await page.goto(`${WEB}${s.path}`, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(
      (path) => document.body.innerText.includes(path === '/admin' ? 'Administration' : 'Profile'),
      s.path, { timeout: 120_000 },
    );
    await page.waitForFunction(
      (path) => {
        const t2 = document.body.innerText;
        return path === '/admin' ? /pending approval|departments ·/.test(t2) : /sign-in|awaiting you|reports due/.test(t2);
      },
      s.path, { timeout: 180_000 },
    ).catch(() => console.log('   (data marker timeout - shooting anyway)'));
    await page.waitForTimeout(2000);
    if (s.dark) {
      // Appearance tab is default; click the Dark swatch label, shoot, restore to System.
      const prev = await page.evaluate(() => document.body.innerText.includes('System'));
      await page.getByText('Dark', { exact: true }).click();
      await page.waitForTimeout(1500);
      await page.screenshot({ path: `${OUT}${s.name}`, fullPage: true });
      await page.getByText(prev ? 'System' : 'Light', { exact: true }).click();
      await page.waitForTimeout(1500);
      console.log(`=== ${s.name} saved (theme restored to ${prev ? 'System' : 'Light'})`);
    } else {
      await page.screenshot({ path: `${OUT}${s.name}`, fullPage: true });
      console.log(`=== ${s.name} saved`);
    }
  } catch (e) {
    console.log(`=== ${s.name} FAILED: ${e.message}`);
    await page.screenshot({ path: `${OUT}${s.name.replace('.png', '-fail.png')}` }).catch(() => {});
  }
  console.log(`--- console for ${s.name} ---`);
  console.log(logs.length ? logs.join('\n') : '(clean)');
  await ctx.close();
}
await browser.close();
