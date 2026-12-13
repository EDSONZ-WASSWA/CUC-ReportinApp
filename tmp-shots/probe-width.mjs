import { chromium } from '../app/node_modules/@playwright/test/index.mjs';
const WEB = 'http://localhost:8081';
const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
const page = await ctx.newPage();
await page.goto(`${WEB}/login`, { waitUntil: 'domcontentloaded' });
const idBox = page.locator('input').first();
await idBox.waitFor({ state: 'visible', timeout: 90_000 });
await idBox.click();
await idBox.pressSequentially('conference.admin@example.test', { delay: 10 });
await page.locator('input[type="password"]').click();
await page.locator('input[type="password"]').pressSequentially('Phase1-Throwaway1', { delay: 10 });
await page.getByRole('button', { name: 'Sign in' }).click();
await page.waitForFunction(() => !!window.localStorage.getItem('cuc.auth.token'), undefined, { timeout: 90_000 });
await page.waitForTimeout(8000);
const report = await page.evaluate(() => {
  const vw = window.innerWidth;
  const bad = [];
  document.querySelectorAll('*').forEach((el) => {
    const r = el.getBoundingClientRect();
    if (r.right > vw + 4 || r.left < -4) {
      bad.push(`${el.tagName} ${el.getAttribute('class')?.slice?.(0, 60) ?? ''} l=${Math.round(r.left)} r=${Math.round(r.right)} w=${Math.round(r.width)}`);
    }
  });
  return { vw, sw: document.documentElement.scrollWidth, bad: bad.slice(0, 30) };
});
console.log(JSON.stringify(report, null, 1));
await browser.close();
