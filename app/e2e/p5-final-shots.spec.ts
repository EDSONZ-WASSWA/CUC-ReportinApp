import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { CONFIG, USER } from './p2-mocks';
import { paperModel } from './p4-mocks';
import { API, DETAIL, DRAFT_DEF, UNITS } from './p5-mocks';
import {
  DETAIL_IN_REVIEW, HOME_CARDS, IMPACT, REQUEST_DECLINED, REQUEST_NEW, REQUEST_OPEN, REVIEW, REVIEWS, SUMMARIES,
} from './p5-owner-mocks';

/**
 * Phase 5 final-round screens with a mocked API: the review (Now and After, staged statistics, Seen by, the paper pane),
 * the giving marker confirm, the withdraw confirm, the request scan links, the builder at 1024 and 1280 px and the stacked
 * property panel under 900 px.
 *   P5_FINAL=1 E2E_BASE_URL=http://127.0.0.1:8132 npx playwright test e2e/p5-final-shots.spec.ts --project=desktop
 * Output: P5_FINAL_DIR (default design/p5/final, gitignored).
 */
const ENABLED = !!process.env.P5_FINAL;
const OUT = process.env.P5_FINAL_DIR ?? path.resolve(__dirname, '../../design/p5/final');
const SCHEMES = ['light', 'dark'] as const;

const ADMIN = { ...USER, permissions: [...USER.permissions, 'form_audiences.manage'] };
const DIRECTOR = {
  ...USER, id: 5, name: 'Dir. Mukasa', roles: ['departmental_director'],
  permissions: ['forms.request', 'reports.view.seen_by', 'reports.export', 'announcements.send'],
  all_postings: [{ post_type: 'unit', position: 'director', unit: { id: 1, key: 'youth_ministries', name: 'Youth Ministries', kind: 'department' } }],
};

// The clubs matrix carries the giving marker so the confirm can be shown.
const GIVING_DEF = { ...DRAFT_DEF, sections: DRAFT_DEF.sections.map((s) => (s.key === 'clubs' ? { ...s, personal_data: 'giving' } : s)) };
const GIVING_DETAIL = { ...DETAIL, draft: { ...DETAIL.draft, definition: GIVING_DEF }, home_stats: DETAIL_IN_REVIEW.home_stats, versions: DETAIL_IN_REVIEW.versions, approvals: DETAIL_IN_REVIEW.approvals };

async function mockApi(page: Page, who: 'admin' | 'director') {
  page.on('pageerror', (e) => console.log('PAGEERROR', e.message));
  await page.context().addInitScript(([api]) => {
    window.localStorage.setItem('api_base', api);
    window.localStorage.setItem('auth.token', 'test-token');
    window.localStorage.setItem('cuc_pref_theme', 'system');
  }, [API] as const);
  await page.route(`${API}/**`, async (route) => {
    const req = route.request();
    const cors = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
    if (req.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: cors });
    const p = new URL(req.url()).pathname.replace('/api/v1/', '');
    const json = (body: unknown) => route.fulfill({ status: 200, headers: cors, contentType: 'application/json', body: JSON.stringify(body) });
    if (p === 'me') return json({ user: who === 'admin' ? ADMIN : DIRECTOR });
    if (p === 'config') return json(CONFIG);
    if (p.startsWith('i18n/')) return json({ locale: p.slice(5), version: 'v-test-1', app: {}, term: {} });
    if (p === 'design/forms') return json({ data: SUMMARIES });
    if (p === 'design/templates') return json({ data: [] });
    if (p === 'design/requests') return json({ data: [REQUEST_NEW, REQUEST_OPEN] });
    if (p === 'design/forms/youth_q') return json(GIVING_DETAIL);
    if (p === 'design/forms/youth_q/impact') return json(IMPACT);
    if (p === 'design/forms/youth_q/home-preview') return json({ cards: HOME_CARDS });
    if (p === 'design/forms/youth_q/paper-preview') return json({ paper: { ...paperModel({ rows: 6 }), sample: true, title: 'YOUTH MINISTRIES QUARTERLY REPORT', form: { key: 'youth_q', version: 1, entry_mode: 'district' }, qr: null } });
    if (p === 'admin/departments') return json({ data: UNITS });
    if (p === 'admin/forms/youth_q/audiences') return json({ ...DETAIL.audiences, staged: null });
    if (p === 'form-requests') return json({ data: [REQUEST_NEW, REQUEST_OPEN, REQUEST_DECLINED] });
    if (p === 'form-reviews') return json({ data: REVIEWS });
    if (p === 'form-reviews/21') return json(REVIEW);
    if (p === 'form-reviews/21/paper-preview') return json({ paper: { ...paperModel({ rows: 6 }), sample: true, title: 'YOUTH MINISTRIES QUARTERLY REPORT', form: { key: 'youth_q', version: 2, entry_mode: 'district' }, qr: null } });
    if (p === 'forms') return json({ data: [{ key: 'youth_q', name: 'Youth Ministries quarterly report', cycle: 'quarterly', subject_level: 'district', department: 'Youth Ministries', owned: true }] });
    if (req.method() === 'GET') return json({ data: [], meta: { last_page: 1, total: 0 }, count: 0 });
    return json({});
  });
}

async function open(page: Page, scheme: 'light' | 'dark', w: number, h: number, route: string, ready: string | RegExp) {
  await page.setViewportSize({ width: w, height: h });
  await page.emulateMedia({ colorScheme: scheme });
  await page.goto(route, { waitUntil: 'load' });
  await expect(page.getByText(ready).first()).toBeVisible({ timeout: 240_000 });
  await page.waitForTimeout(800);
}

const shot = (page: Page, name: string, w: number, scheme: string, full = true) =>
  page.screenshot({ path: path.join(OUT, `${name}_${w}_${scheme}.png`), fullPage: full });

test.describe('p5 final-round screens', () => {
  test.skip(!ENABLED, 'set P5_FINAL=1');
  test.setTimeout(900_000);

  for (const scheme of SCHEMES) {
    for (const w of [1440, 390] as const) {
      test(`review: now and after, staged statistics, seen by, paper at ${w} (${scheme})`, async ({ page }) => {
        await mockApi(page, 'director');
        await open(page, scheme, w, w === 390 ? 3000 : 2000, '/reviews/forms/21', 'What changes'); // tall: the page scrolls inside a container, so a full-page shot would only show the window
        await shot(page, 'review', w, scheme);
        await page.getByRole('radio', { name: 'Preview' }).click();
        await page.waitForTimeout(1500);
        // L166: the review opens on the Paper tab; three panes only from 1240 px of content.
        await expect(page.getByText('Sample').first()).toBeVisible({ timeout: 60_000 });
        await page.waitForTimeout(1200);
        await shot(page, 'review-paper', w, scheme, w === 390);
      });

      test(`request scan links and the withdraw confirm at ${w} (${scheme})`, async ({ page }) => {
        await mockApi(page, 'director');
        await open(page, scheme, w, w === 390 ? 1600 : 1000, '/requests/forms', 'Your requests');
        await expect(page.getByText('youth-report-page-1.jpg').first()).toBeVisible();
        await shot(page, 'request-scans', w, scheme);
        await page.getByRole('button', { name: 'Withdraw' }).first().click();
        await page.waitForTimeout(600);
        await shot(page, 'withdraw-confirm', w, scheme, false);
      });
    }

    // L166: the review preview at 1440 with the menu open (content under 1240: tabs, Paper first) and collapsed (three panes).
    test(`review preview layouts at 1440 (${scheme})`, async ({ page }) => {
      await mockApi(page, 'director');
      await open(page, scheme, 1440, 1100, '/reviews/forms/21', 'What changes');
      await page.getByRole('radio', { name: 'Preview' }).click();
      console.log('tabs at menu open:', await page.getByRole('tab', { name: 'Paper' }).count());
      await expect(page.getByText('Sample').first()).toBeVisible({ timeout: 60_000 });
      await page.waitForTimeout(1200);
      await shot(page, 'review-tabs', 1440, scheme, false);
      await page.getByRole('button', { name: 'Collapse menu' }).click();
      await page.waitForTimeout(800);
      const three = await page.getByRole('tab', { name: 'Paper' }).count() === 0;
      console.log('collapsed menu gives three panes:', three);
      await shot(page, 'review-panes', 1440, scheme, false);
    });

    // Wide pages (review, builder) cap at 1600 px; 1920 with the menu open gives about 1630, so three panes.
    test(`review preview three panes at 1920 (${scheme})`, async ({ page }) => {
      await mockApi(page, 'director');
      await open(page, scheme, 1920, 1100, '/reviews/forms/21', 'What changes');
      await page.getByRole('radio', { name: 'Preview' }).click();
      await expect(page.getByText('Sample').first()).toBeVisible({ timeout: 60_000 });
      await page.waitForTimeout(1500);
      console.log('tabs at 1920:', await page.getByRole('tab', { name: 'Paper' }).count());
      await shot(page, 'review-panes', 1920, scheme, false);
    });

    for (const w of [1280, 1024] as const) {
      test(`builder preview tab at ${w} (${scheme})`, async ({ page }) => {
        await mockApi(page, 'admin');
        await open(page, scheme, w, 1100, '/admin/forms/youth_q', 'Youth Ministries quarterly report');
        await page.getByRole('radio', { name: 'Preview' }).click();
        await page.waitForTimeout(800);
        await page.getByRole('tab', { name: 'Paper' }).click();
        await expect(page.getByText('Sample').first()).toBeVisible({ timeout: 60_000 });
        await page.waitForTimeout(1200);
        await shot(page, 'builder-preview', w, scheme, false);
      });
    }

    test(`giving marker confirm at 1440 (${scheme})`, async ({ page }) => {
      await mockApi(page, 'admin');
      await open(page, scheme, 1440, 1000, '/admin/forms/youth_q', 'Youth Ministries quarterly report');
      await page.getByRole('button', { name: /Clubs by type/ }).first().click();
      const toggle = page.getByRole('switch', { name: 'Personal data' }).first();
      await toggle.scrollIntoViewIfNeeded();
      await expect(toggle).toBeVisible();
      await toggle.click();
      await page.waitForTimeout(600);
      await shot(page, 'giving-confirm', 1440, scheme, false);
    });

    // Editing starts at 1024 px; at 1024 the content is under 900 px, so the property panel is stacked below the canvas.
    for (const w of [1280, 1024] as const) {
      test(`builder at ${w} (${scheme})`, async ({ page }) => {
        await mockApi(page, 'admin');
        await open(page, scheme, w, w === 1024 ? 2600 : 1000, '/admin/forms/youth_q', 'Youth Ministries quarterly report');
        await page.getByRole('button', { name: 'Youth members at end of quarter' }).first().click();
        await expect(page.getByText('Smallest value')).toBeVisible();
        await page.waitForTimeout(500);
        await shot(page, 'builder', w, scheme, false);
      });
    }
  }
});
