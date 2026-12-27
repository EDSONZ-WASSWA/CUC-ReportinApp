import { test, type Page } from '@playwright/test';
import path from 'node:path';

import { API as P6_API, mockP6 } from './p6-mocks';
import { mockP7 } from './p7-mocks';

/**
 * Phase 7 screenshots with a mocked API (no backend). Skipped in the default e2e run.
 *   P7_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8177 npx playwright test e2e/p7-shots.spec.ts --project=desktop
 * Serve an `npx expo export --platform web` build at E2E_BASE_URL. Output: P7_SHOTS_DIR (default design/p7, gitignored).
 */
const ENABLED = !!process.env.P7_SHOTS;
const OUT = process.env.P7_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p7');
const SIZES = [{ size: '1440', width: 1440, tall: 2000 }, { size: '390', width: 390, tall: 3400 }];
const SCHEMES = ['light', 'dark'] as const;

const press = (page: Page, name: string) => page.getByRole('radio', { name, exact: true }).click();

/** L207.3: a pastor with one report waiting to send and one the server refused (the PUTs never get through). */
async function mockQueued(page: Page) {
  await mockP6(page, 'pastor');
  await page.context().addInitScript(() => {
    const batch = JSON.stringify([{ paths: ['a.a1'], values: { 'a.a1': 5 }, base_version: 1, queued_at: '2026-12-27T09:00:00Z' }]);
    window.localStorage.setItem('offline:u1:queue:916', batch);
    window.localStorage.setItem('offline:u1:queue:913', batch);
    window.localStorage.setItem('offline:u1:refused:913', 'true');
  });
  await page.route(`${P6_API}/submissions/**`, (route) => (route.request().method() === 'PUT' ? route.abort() : route.fallback()));
}

const signOut = async (page: Page) => {
  await page.getByRole('button', { name: 'Sign out' }).last().click();
};

const SHOTS: { name: string; route: string; queued?: boolean; emptyHome?: boolean; act?: (page: Page, width: number) => Promise<void> }[] = [
  { name: 'department-home', route: '/dashboard' },
  { name: 'department-home-empty', route: '/dashboard', emptyHome: true },
  { name: 'request-preset', route: '/requests/forms/new?kind=change&form=youth_q' },
  { name: 'announcements-open', route: '/announcements?id=9' },
  { name: 'my-reports', route: '/reports' },
  // At 1440 a report opens beside the tree; at 390 the same tap opens the report page, so only the wide one is taken.
  { name: 'my-reports-panel', route: '/reports', act: async (page, width) => { if (width >= 1200) await page.getByRole('button', { name: /Youth Ministries Quarterly Report Q4 2026: Submitted$/ }).first().click(); } },
  { name: 'zone-summary', route: '/union-reports?form=youth_q&period=4&zone=1' },
  { name: 'union-report', route: '/union-reports' },
  { name: 'announcements-inbox', route: '/announcements' },
  { name: 'announcements-compose', route: '/announcements?tab=new', act: async (page) => { await press(page, 'Pastors'); } },
  { name: 'announcements-sent', route: '/announcements?tab=sent' },
  { name: 'waiting-home', route: '/dashboard', queued: true },
  { name: 'waiting-my-forms', route: '/forms', queued: true },
  { name: 'signout-question', route: '/profile', queued: true, act: signOut },
  { name: 'signin-note', route: '/profile', queued: true, act: async (page) => {
    await signOut(page);
    await page.waitForTimeout(1000);
    await signOut(page);
  } },
];

test.describe('p7 screenshots', () => {
  test.skip(!ENABLED, 'set P7_SHOTS=1');
  test.setTimeout(600_000);
  for (const scheme of SCHEMES) {
    for (const s of SHOTS) {
      test(`${s.name} ${scheme}`, async ({ page }) => {
        await page.emulateMedia({ colorScheme: scheme });
        if (s.queued) await mockQueued(page);
        else await mockP7(page, { emptyHome: s.emptyHome });
        for (const v of SIZES) {
          if (s.name === 'my-reports-panel' && v.width < 1200) continue;
          // a tall window so the whole page is in one image (the page scrolls inside the shell)
          await page.setViewportSize({ width: v.width, height: v.tall });
          await page.goto(s.route, { waitUntil: 'load' });
          await page.waitForTimeout(3000);
          if (s.act) {
            await s.act(page, v.width);
            await page.waitForTimeout(2000);
          }
          await page.screenshot({ path: path.join(OUT, `${s.name}-${v.size}-${scheme}.png`), fullPage: false });
        }
      });
    }
  }
});
