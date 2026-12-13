import { chromium } from '../app/node_modules/@playwright/test/index.mjs';
const WEB = 'http://localhost:8081';
const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
const page = await ctx.newPage();
page.on('response', async (r) => {
  if (/churches|my\/forms|dashboard|\/me/.test(r.url())) {
    console.log(r.status(), r.url());
    try { console.log('   ', (await r.text()).slice(0, 300)); } catch {}
  }
});
await page.goto(`${WEB}/login`, { waitUntil: 'domcontentloaded' });
const idBox = page.locator('input').first();
await idBox.waitFor({ state: 'visible', timeout: 90_000 });
await idBox.click();
await idBox.pressSequentially('test.pastor@example.test', { delay: 15 });
await page.locator('input[type="password"]').click();
await page.locator('input[type="password"]').pressSequentially('Pastor-Test1', { delay: 15 });
await page.getByRole('button', { name: 'Sign in' }).click();
await page.waitForFunction(() => !!window.localStorage.getItem('cuc.auth.token'), undefined, { timeout: 90_000 });
await page.waitForTimeout(8000);
const text = await page.locator('body').innerText();
console.log('--- BODY TEXT (first 800) ---\n', text.slice(0, 800));
await page.screenshot({ path: 'D:\\CUC App\\CUCReporting_App\\tmp-shots\\probe-pastor.png', fullPage: true });
await browser.close();
