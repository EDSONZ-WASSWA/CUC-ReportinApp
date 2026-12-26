import { readFileSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';

import { mockApi, role } from './p3-mocks';
import { mockPaper } from './p4-mocks';

/**
 * The youth_q paper after D87 (item 3 the membership matrix; item 4 with 4a and 4b; the persons matrix with its total row),
 * served to the report paper view and compared with the PDF made from the same paper model (L129).
 *   P5_YOUTH=1 E2E_BASE_URL=http://127.0.0.1:8133 npx playwright test e2e/p5-youth-paper.spec.ts --project=desktop
 * Output: P5_FINAL_DIR (default design/p5/final, gitignored), youth_q-paper_<width>_<scheme>.png.
 */
const MODEL = JSON.parse(readFileSync(path.resolve(__dirname, 'fixtures/youth_q-d87-paper.json'), 'utf8'));
const OUT = process.env.P5_FINAL_DIR ?? path.resolve(__dirname, '../../design/p5/final');

test.describe('youth_q paper after D87', () => {
  test.skip(!process.env.P5_YOUTH, 'set P5_YOUTH=1');
  for (const width of [1440, 390]) {
    for (const scheme of ['light', 'dark'] as const) {
      test(`paper view at ${width} px, ${scheme}`, async ({ page }) => {
        await page.setViewportSize({ width, height: width === 1440 ? 2700 : 1000 });
        await page.emulateMedia({ colorScheme: scheme });
        await mockApi(page, role('officer'));
        await mockPaper(page);
        await page.route(/\/submissions\/812\/paper(\?.*)?$/, (route) => route.request().method() === 'GET'
          ? route.fulfill({ status: 200, headers: { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*' }, contentType: 'application/json', body: JSON.stringify({ paper: MODEL }) })
          : route.fallback());
        await page.goto('/reports/812');
        const sheets = page.locator('[data-paper-page]');
        await expect(sheets.first()).toBeVisible();
        if (width === 1440) {
          // Same as the PDF: two pages, the persons matrix last on page 1, B to D on page 2.
          await expect(sheets).toHaveCount(2);
          const p1 = await sheets.nth(0).innerText();
          const p2 = await sheets.nth(1).innerText();
          expect(p1).toContain('PERSONS INVESTED AND INDUCTED, BY CLUB');
          expect(p1).toContain('4a');
          expect(p1).toContain('4b');
          expect(p2.trimStart().startsWith('B.')).toBe(true);
          expect(p2).toContain('D. MUSIC MINISTRIES');
          expect(p2).not.toContain('PERSONS INVESTED');
        }
        await page.waitForTimeout(400);
        await page.screenshot({ path: path.join(OUT, `youth_q-paper_${width}_${scheme}.png`) });
        // Each sheet whole, to set beside the PDF pages.
        for (const n of [0, 1]) {
          await sheets.nth(n).scrollIntoViewIfNeeded();
          await sheets.nth(n).screenshot({ path: path.join(OUT, `youth_q-paper_${width}_${scheme}_page${n + 1}.png`) });
        }
      });
    }
  }
});
