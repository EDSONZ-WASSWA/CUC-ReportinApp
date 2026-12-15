// Throwaway dept/pastor dashboard+reports screenshots — NOT part of app/e2e.
// Expects Expo web on :8090 and API on :8020 (localStorage cuc_api_base override).
import { chromium } from '../app/node_modules/@playwright/test/index.mjs';

const WEB = 'http://localhost:8090';
const API = 'http://127.0.0.1:8020/api/v1';
const OUT = 'D:\\CUC App\\CUCReporting_App\\tmp-shots\\';

const DEPT = ['smoke.dept@example.test', 'R5b-Smoke1'];
const PASTOR = ['test.pastor@example.test', 'Pastor-Test1'];
const ADMIN = ['conference.admin@example.test', 'Phase1-Throwaway1'];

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
  { name: 'dept-dashboard-1440.png', creds: DEPT, w: 1440, h: 2600, path: '/dashboard', marker: /Membership|Baptisms|Submitted/ },
  { name: 'dept-dashboard-390.png', creds: DEPT, w: 390, h: 844, path: '/dashboard', marker: /Membership|Baptisms|Submitted/ },
  { name: 'pastor-dashboard-1440.png', creds: PASTOR, w: 1440, h: 2600, path: '/dashboard', marker: /Membership|Baptisms|Submitted|due/i },
  { name: 'pastor-dashboard-390.png', creds: PASTOR, w: 390, h: 844, path: '/dashboard', marker: /Membership|Baptisms|Submitted|due/i },
  { name: 'pastor-reports-1440.png', creds: PASTOR, w: 1440, h: 2600, path: '/reports', marker: /Reports|Submitted|district/i, expand: true },
  { name: 'pastor-reports-390.png', creds: PASTOR, w: 390, h: 844, path: '/reports', marker: /Reports|Submitted|district/i, expand: true },
  { name: 'dept-reports-1440.png', creds: DEPT, w: 1440, h: 2600, path: '/reports', marker: /Reports|Submitted/i },
  { name: 'profile-dept-390.png', creds: DEPT, w: 390, h: 844, path: '/profile', marker: /Profile|Appearance|Language/i },
  { name: 'profile-pastor2-390.png', creds: PASTOR, w: 390, h: 844, path: '/profile', marker: /Profile|Appearance|Language/i },
  { name: 'admin-dashboard-1440.png', creds: ADMIN, w: 1440, h: 2600, path: '/dashboard', marker: /Membership|Baptisms|Submitted/ },
  { name: 'admin-dashboard-390.png', creds: ADMIN, w: 390, h: 844, path: '/dashboard', marker: /Membership|Baptisms|Submitted/ },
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
    await login(page, s.creds[0], s.creds[1]);
    await page.goto(`${WEB}${s.path}`, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction((re) => new RegExp(re).test(document.body.innerText), s.marker.source, { timeout: 180_000 })
      .catch(() => console.log('   (data marker timeout - shooting anyway)'));
    await page.waitForTimeout(2500);
    if (s.expand) {
      // Grouped roster: click the first expandable district row to show the church table.
      const rows = page.locator('text=/›|▸|>/').filter({ hasText: /./ });
      const district = page.getByText(/Central|Makerere|Bunga|District/i).first();
      await district.click({ timeout: 5000 }).catch(() => {});
      await page.waitForTimeout(2500);
      // second level: a district inside a zone
      const dist2 = page.getByText(/Bunga Central|Makerere/i).last();
      await dist2.click({ timeout: 4000 }).catch(() => {});
      await page.waitForTimeout(2500);
    }
    await page.screenshot({ path: `${OUT}${s.name}`, fullPage: true });
    console.log(`=== ${s.name} saved`);
  } catch (e) {
    console.log(`=== ${s.name} FAILED: ${e.message}`);
    await page.screenshot({ path: `${OUT}${s.name.replace('.png', '-fail.png')}` }).catch(() => {});
  }
  console.log(`--- console for ${s.name} ---`);
  console.log(logs.length ? logs.join('\n') : '(clean)');
  await ctx.close();
}
await browser.close();
