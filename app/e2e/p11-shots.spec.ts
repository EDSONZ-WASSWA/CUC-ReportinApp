import { expect, test, type Page } from '@playwright/test';
import path from 'node:path';

import { mockP11, type P11Who } from './p11-mocks';
import { fillSubmission, mockP6 } from './p6-mocks';

/**
 * Phase 11: the treasury screens with a mocked API. Skipped in the default e2e run.
 *   P11_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8102 npx playwright test e2e/p11-shots.spec.ts --project=desktop
 * Output: P11_SHOTS_DIR (default design/p11, gitignored).
 */
const ENABLED = !!process.env.P11_SHOTS;
const OUT = process.env.P11_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p11');
const LOOKS = (['1440', '390'] as const).flatMap((size) => (['light', 'dark'] as const).map((scheme) => ({ size, scheme })));

/** name, who, path, a text that shows the data arrived. */
const SCREENS: [string, P11Who, string, string | RegExp][] = [
  ['treasurer-home', 'treasurer', '/dashboard', 'Total received'],
  ['this-sabbath', 'treasurer', '/treasury/sabbath', /Nakato Grace/],
  ['declaration', 'treasurer', '/treasury/declaration', 'LOCAL CHURCH TREASURY CASH DECLARATION FORM'],
  ['givers', 'treasurer', '/treasury/givers', 'Okello Peter'],
  ['history', 'treasurer', '/treasury/history', /19 December 2026/],
  ['weekly-report-sent', 'treasurer', '/reports/2', /Deposit slip/],
  ['register', 'treasurer', '/treasury/register?church=1&period=12', 'TITHE AND OFFERING REGISTER'],
  ['pastor-home', 'pastor', '/dashboard', '2 treasurer registrations are waiting.'],
  ['approvals', 'pastor', '/treasurer-approvals', 'Sarah Namutebi'],
  ['pastor-weekly-report', 'pastor', '/reports/2', /Deposit slip/],
  ['analysis', 'pastor', '/treasury/analysis', 'SABBATH COLLECTIONS ANALYSIS'],
  ['workspace-weekly', 'et', '/workspace', 'Wandegeya Church'],
  ['workspace-ledger', 'et', '/workspace?tab=ledger', 'Tithe'],
  ['workspace-trust-local', 'et', '/workspace?tab=trust_local', 'Combined, kept'],
  ['workspace-exceptions', 'et', '/workspace?tab=exceptions', /Receipt 57/],
  ['workspace-remittances', 'et', '/workspace?tab=remittances', 'R-0042, R-0043, R-0051'],
  ['workspace-trends', 'et', '/workspace?tab=trends', '13.64%'],
  ['settings-funds', 'it', '/admin/settings?section=money', 'Sabbath School'],
  ['rollup-locked', 'treasurer', '/forms/1', /Sabbaths confirmed/],
  ['workspace-statements', 'et', '/workspace?tab=statements', 'Statements'],
  ['workspace-start-dates', 'et', '/workspace?tab=start_dates', 'Start dates'],
  ['auditors', 'et', '/auditors', 'Ben Auditor'],
  ['declaration-alone', 'treasurer', '/reports/2?part=declaration', 'Show the whole report'],
  ['no-access', 'pastor', '/treasury/givers', 'No access'],
  ['targets', 'et', '/targets', 'Wandegeya Church'],
  ['auditor-home', 'auditor', '/dashboard', 'Kasubi Church'],
  ['audit-church', 'auditor', '/audit/1', 'Weekly reports'],
  ['audit-periods', 'auditor', '/audit/1?tab=audited', 'Q3 2026'],
  ['audit-findings', 'auditor', '/audit/findings', /receipt book shows/],
];

async function open(page: Page, who: P11Who, url: string, text: string | RegExp, filled = false) {
  const mocks = await mockP11(page, who, { filled });
  await page.goto(url);
  await expect(page.getByText(text).first()).toBeVisible({ timeout: 60_000 });
  await page.waitForTimeout(800);
  return mocks;
}

test.describe('p11 treasury', () => {
  test.skip(!ENABLED, 'set P11_SHOTS=1');
  test.setTimeout(600_000);

  for (const { size, scheme } of LOOKS) {
    for (const [name, who, url, text] of SCREENS) {
      test(`${name} ${size} ${scheme}`, async ({ page }) => {
        await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1100 : 1400 });
        await page.emulateMedia({ colorScheme: scheme });
        const errors: string[] = [];
        page.on('pageerror', (e) => errors.push(e.message));
        await open(page, who, url, text, name === 'rollup-locked');
        // A missing translation shows as its key.
        await expect(page.getByText(/\bp11\.|\bnav\./)).toHaveCount(0);
        await page.screenshot({ path: path.join(OUT, `${name}-${size}-${scheme}.png`) });
        expect(errors).toEqual([]);
      });
    }
  }

  for (const { size, scheme } of LOOKS) {
    test(`correction and church start date ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1100 : 1400 });
      await page.emulateMedia({ colorScheme: scheme });
      await open(page, 'auditor', '/reports/2', /Deposit slip/);
      await page.getByRole('button', { name: 'Raise a finding' }).click();
      await expect(page.getByText('Part of the report').first()).toBeVisible();
      await page.screenshot({ path: path.join(OUT, `finding-raise-${size}-${scheme}.png`) });
    });
  }

  for (const { size, scheme } of LOOKS) {
    test(`weekly paper, both papers ${size} ${scheme}`, async ({ page }) => {
      // Tall enough that both papers are on screen at once.
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 3800 : 1600 });
      await page.emulateMedia({ colorScheme: scheme });
      await open(page, 'treasurer', '/reports/2', /Deposit slip/);
      const paper = page.locator('[data-paper-pages]').first();
      await expect(paper.getByText('LOCAL CHURCH TREASURY CASH DECLARATION FORM').first()).toBeAttached({ timeout: 60_000 });
      await paper.screenshot({ path: path.join(OUT, `weekly-paper-${size}-${scheme}.png`) });
    });
  }

  for (const { size, scheme } of LOOKS) {
    test(`closed draft and cancel ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1100 : 1400 });
      await page.emulateMedia({ colorScheme: scheme });
      const headers = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
      const give = (data: unknown) => async (route: Parameters<Parameters<Page['route']>[1]>[0]) =>
        route.request().method() === 'OPTIONS' ? route.fallback() : route.fulfill({ headers, contentType: 'application/json', body: JSON.stringify(data) });

      await mockP11(page, 'treasurer');
      const closed = {
        form: { key: 'church_weekly', title: 'Church Weekly Treasury Report', cycle: 'weekly' },
        period: { id: 301, label: 'Sabbath 26 September 2026', due_on: '2026-09-29', ends_on: '2026-09-26' },
        submission_id: 1, display_status: 'overdue', closed: 'period_audited', completeness_pct: 60, days_left: -92, send_open: true,
        department: null, subject: { type: 'church', id: 1, name: 'Kasubi Church' },
      };
      await page.route(/\/my\/forms/, give({ data: [closed], meta: { reminder_days_before: [], reminder_days_after: [] } }));
      // The treasurer's weeks are listed in History; a closed draft there only reads.
      await page.route(/\/submissions\?/, give({ data: [
        { id: 2, status: 'submitted', display_status: 'submitted', period: { id: 402, label: 'Sabbath 19 December 2026' }, submitted_at: '2026-12-19T16:10:00Z', reference_no: 'W-2', closed: null },
        { id: 1, status: 'draft', display_status: 'overdue', period: closed.period, submitted_at: null, reference_no: 'W-1', closed: 'period_audited' },
      ], meta: { current_page: 1, last_page: 1, total: 2 } }));
      await page.goto('/treasury/history');
      await expect(page.getByText('Period audited')).toBeVisible({ timeout: 60_000 });
      await page.screenshot({ path: path.join(OUT, `closed-draft-${size}-${scheme}.png`) });
      await page.goto('/forms/1');
      await expect(page).toHaveURL(/\/reports\/1$/, { timeout: 60_000 });
      await expect(page.getByRole('button', { name: /^(Continue|Send)/ })).toHaveCount(0);

      await mockP11(page, 'et');
      const base = { church: null, district: { id: 3, name: 'Makerere District' }, ends_on: null, status: 'confirmed', assigned_by: { id: 3, name: 'Treasurer Moses' }, confirmed_by: { id: 3, name: 'Treasurer Moses' }, confirmed_at: '2026-12-01T09:00:00Z', lapses_at: null };
      await page.route(/\/auditor-assignments$/, give({ data: [
        { ...base, id: 1, auditor: { id: 60, name: 'Ann Auditor' }, starts_on: '2099-01-01' },
        { ...base, id: 2, auditor: { id: 61, name: 'Ben Auditor' }, starts_on: '2026-01-01' },
        { ...base, id: 3, auditor: { id: 62, name: 'Carol Auditor' }, starts_on: '2099-01-01', ends_on: '2098-12-31', status: 'cancelled' },
      ] }));
      await page.goto('/auditors');
      await expect(page.getByRole('button', { name: 'Cancel', exact: true })).toHaveCount(1, { timeout: 60_000 });
      await expect(page.getByRole('button', { name: 'End today', exact: true })).toHaveCount(1);
      await expect(page.getByText('Cancelled', { exact: true })).toBeVisible();
      await page.screenshot({ path: path.join(OUT, `auditor-cancel-${size}-${scheme}.png`) });
    });
  }

  for (const { size, scheme } of LOOKS) {
    test(`merge already waiting ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1100 : 1400 });
      await page.emulateMedia({ colorScheme: scheme });
      await mockP11(page, 'treasurer');
      let sent = false;
      const waiting = { id: 5, church_id: 1, keep: { id: 11, name: 'Nakato Grace' }, merge: { id: 12, name: 'Okello Peter' }, note: null, status: 'pending', proposed_by: { id: 40, name: 'Tina Treasurer' }, proposed_at: '2026-12-20T09:00:00Z', decided_by: null, decided_at: null, decision_note: null };
      const headers = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
      await page.route(/giver-merges/, async (route) => {
        const method = route.request().method();
        if (method === 'OPTIONS') return route.fallback();
        if (method === 'POST') {
          sent = true;
          return route.fulfill({ status: 409, headers, contentType: 'application/json', body: JSON.stringify({ error: { code: 'merge_pending', message: 'A merge is pending.', details: null } }) });
        }
        return route.fulfill({ headers, contentType: 'application/json', body: JSON.stringify({ data: sent ? [waiting] : [] }) });
      });
      await page.goto('/treasury/givers');
      await page.getByRole('button', { name: 'Propose a merge' }).click();
      for (const [label, name] of [['Keep this name', 'Nakato Grace'], ['Duplicate to merge into it', 'Okello Peter']] as const) {
        // A phone opens the list as a sheet from a button named for the field and its value.
        if (size === '390') await page.getByRole('button', { name: new RegExp(`^${label}:`) }).click();
        else await page.getByLabel(label, { exact: true }).last().click();
        await page.getByRole('option').filter({ hasText: name, visible: true }).or(page.getByRole('button', { name, exact: true }).filter({ visible: true })).first().click();
      }
      await page.getByRole('button', { name: 'Send to the pastor' }).click();
      await expect(page.getByText('A merge of these two is already waiting.')).toBeVisible();
      await page.screenshot({ path: path.join(OUT, `merge-waiting-${size}-${scheme}.png`) });
    });

    test(`church by church from weekly reports ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1100 : 1400 });
      await page.emulateMedia({ colorScheme: scheme });
      await mockP6(page, 'pastor');
      const headers = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
      const rollups = { 'churches.church_4.tithe': { value: '2100000.0000', currency: 'UGX', weeks_final: 3, weeks_expected: 4, locked: true } };
      const church_rows = [{ church_id: 4, name: 'Mulago', status: 'not_started', weekly: { weeks_final: 3, weeks_expected: 4 } }];
      await page.route(/submissions\/901$/, (route) => (route.request().method() === 'GET'
        ? route.fulfill({ headers, contentType: 'application/json', body: JSON.stringify({ submission: { ...fillSubmission, rollups, church_rows } }) })
        : route.fallback()));
      await page.goto('/forms/901');
      await page.getByRole('radio', { name: 'Church by church' }).click();
      await expect(page.getByText('From weekly reports')).toBeVisible();
      await expect(page.getByText('3 of 4 Sabbaths confirmed')).toBeVisible();
      await page.screenshot({ path: path.join(OUT, `church-chip-${size}-${scheme}.png`) });
    });
  }

  for (const { size, scheme } of LOOKS) {
    test(`analysis button ${size} ${scheme}`, async ({ page }) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1100 : 1400 });
      await page.emulateMedia({ colorScheme: scheme });
      await mockP11(page, 'pastor');
      const headers = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
      await page.route(/submissions\/901$/, (route) => (route.request().method() === 'GET'
        ? route.fulfill({ headers, contentType: 'application/json', body: JSON.stringify({ submission: { ...fillSubmission, church_rows: [{ church_id: 4, name: 'Mulago', status: 'not_started', weekly: { weeks_final: 3, weeks_expected: 4 } }] } }) })
        : route.fallback()));
      const button = page.getByRole('button', { name: 'Sabbath collections analysis' });
      await page.goto('/treasurer-approvals');
      await expect(button).toBeVisible({ timeout: 60_000 });
      await page.screenshot({ path: path.join(OUT, `analysis-button-approvals-${size}-${scheme}.png`) });
      await page.goto('/forms/901');
      await page.getByRole('radio', { name: 'Church by church' }).click();
      await expect(button.filter({ visible: true })).toBeVisible();
      await page.screenshot({ path: path.join(OUT, `analysis-button-churches-${size}-${scheme}.png`) });
    });
  }

  test('D2: a pastor sees the merge by name, the IT admin sees no giving screen', async ({ page }) => {
    await open(page, 'it', '/auditors', 'Ben Auditor');
    await page.goto('/treasury/register?church=1&period=12');
    await expect(page.getByText('No access').first()).toBeVisible();
    await page.goto('/treasury/givers');
    await expect(page.getByText('No access').first()).toBeVisible();
    await expect(page.getByText('Nakato Grace')).toHaveCount(0);
  });
});
