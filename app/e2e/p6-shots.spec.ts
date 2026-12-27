import { test } from '@playwright/test';
import path from 'node:path';

import { mockP6, type P6Who } from './p6-mocks';

/**
 * Phase 6 screenshots with a mocked API (no backend). Skipped in the default e2e run.
 *   P6_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8099 npx playwright test e2e/p6-shots.spec.ts --project=desktop
 * Serve an `npx expo export --platform web` build at E2E_BASE_URL. Output: P6_SHOTS_DIR (default design/p6, gitignored).
 */
const ENABLED = !!process.env.P6_SHOTS;
const OUT = process.env.P6_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p6');
const SIZES = [{ size: '1440', width: 1440, height: 1000, tall: 2400 }, { size: '390', width: 390, height: 844, tall: 4600 }];
const SCHEMES = ['light', 'dark'] as const;

const SHOTS: { name: string; who: P6Who; route: string; full?: boolean; act?: 'dropdown' | 'fill' | 'edit' }[] = [
  { name: 'pastor-home', who: 'pastor', route: '/dashboard', full: true },
  { name: 'pastor-my-forms', who: 'pastor', route: '/forms', full: true },
  { name: 'fill-church-switch', who: 'pastor', route: '/forms/901', full: true },
  { name: 'fill-church-list', who: 'pastor', route: '/forms/901', full: true, act: 'fill' },
  { name: 'preview-submit', who: 'pastor', route: '/forms/901/preview', full: true },
  { name: 'reports', who: 'pastor', route: '/reports', full: true },
  { name: 'edit-sheet', who: 'pastor', route: '/forms/902?edit=1', full: false, act: 'edit' },
  { name: 'sign-off-list', who: 'pastor', route: '/sign-off', full: true },
  { name: 'sign-off-report', who: 'pastor', route: '/reports/61', full: true },
  { name: 'zone-home', who: 'zone', route: '/dashboard', full: true },
  { name: 'station-home', who: 'station', route: '/dashboard', full: true },
];

test.describe('p6 screenshots', () => {
  test.skip(!ENABLED, 'set P6_SHOTS=1');
  test.setTimeout(600_000);
  for (const scheme of SCHEMES) {
    for (const s of SHOTS) {
      test(`${s.name} ${scheme}`, async ({ page }) => {
        await page.emulateMedia({ colorScheme: scheme });
        await mockP6(page, s.who);
        for (const v of SIZES) {
          // a tall window so the whole page is in one image (the page scrolls inside the shell)
          await page.setViewportSize({ width: v.width, height: s.full ? v.tall : v.height });
          await page.goto(s.route, { waitUntil: 'load' });
          await page.waitForTimeout(3500);
          if (s.act === 'fill') {
            await page.getByRole('radio', { name: 'Church by church' }).click().catch(() => page.getByText('Church by church').first().click());
            await page.waitForTimeout(1200);
          }
          if (s.act === 'edit') {
            const inputs = page.locator('input');
            for (let i = 0; i < await inputs.count(); i += 1) {
              if (await inputs.nth(i).inputValue().catch(() => '') === '410') { await inputs.nth(i).fill('380'); await inputs.nth(i).blur(); break; }
            }
            await page.waitForTimeout(600);
            await page.getByRole('button', { name: /Review changes/ }).first().click().catch(() => page.getByText('Review changes').first().click());
            await page.waitForTimeout(1500);
          }
          if (s.name === 'zone-home') {
            // the zone leader starts in the district view; the shell switch moves Home to the zone
            await page.getByRole('radio', { name: 'My zone' }).click().catch(() => page.getByText('My zone').first().click());
            await page.waitForTimeout(2500);
          }
          await page.screenshot({ path: path.join(OUT, `${s.name}-${v.size}-${scheme}.png`), fullPage: false });
        }
      });
    }
  }
});
