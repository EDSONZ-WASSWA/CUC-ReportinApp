import { expect, test, type Page, type Route } from '@playwright/test';
import path from 'node:path';

import { USER } from './p2-mocks';
import { mockAccounts } from './p9-accounts-mocks';
import { API, mockP8 } from './p8-mocks';
import { DETAIL_IN_REVIEW, IMPACT } from './p5-owner-mocks';

/**
 * L265: an officer confirms a seat or a delegation, the IT admin's rows that wait for it, and the publish
 * dialog that asks who approved a changed due date. Mocked API; skipped in the default e2e run.
 *   P9_SHOTS=1 E2E_BASE_URL=http://127.0.0.1:8082 npx playwright test e2e/p9-confirm.spec.ts --project=desktop
 */
const ENABLED = !!process.env.P9_SHOTS;
const OUT = process.env.P9_SHOTS_DIR ?? path.resolve(__dirname, '../../design/p9');
const LOOKS = (['1440', '390'] as const).flatMap((size) => (['light', 'dark'] as const).map((scheme) => ({ size, scheme })));

const shot = async (page: Page, size: string, scheme: string, name: string) => {
  await page.waitForTimeout(500);
  await page.screenshot({ path: path.join(OUT, `${name}-${size}-${scheme}.png`) });
};
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true });

const cors = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
const json = (route: Route, body: unknown, status = 200) =>
  route.fulfill({ status, headers: cors, contentType: 'application/json', body: JSON.stringify(body) });

/** Answers `handle` first; what it leaves goes to the mocks set before it. */
async function override(page: Page, handle: (p: string, method: string, body: unknown, url: URL) => { body: unknown; status?: number } | null) {
  await page.route(`${API}/**`, async (route) => {
    const req = route.request();
    if (req.method() === 'OPTIONS') return route.fallback();
    const url = new URL(req.url());
    const found = handle(url.pathname.replace('/api/v1/', ''), req.method(), req.postData() ? req.postDataJSON() : null, url);
    return found ? json(route, found.body, found.status) : route.fallback();
  });
}

const soon = new Date(Date.now() + 6 * 86_400_000).toISOString();
const confirmation = (kind: 'assistant_seat' | 'delegation', id: number) => ({
  kind, id, status: 'pending', holder: { id: 60 + id, name: kind === 'assistant_seat' ? 'Grace Namuli' : 'Pr. Ann Nambi' },
  prepared_by: { id: 1, name: 'Ivy Admin' }, requested_at: new Date().toISOString(), lapses_at: soon, decided_at: null,
  seat: kind === 'assistant_seat' ? { permissions: ['reports.view.all', 'reports.export'] } : null,
  delegation: kind === 'delegation' ? { district: { id: 7, name: 'Makerere' }, form: null, expires_on: '2027-03-31' } : null,
});

async function officer(page: Page) {
  const answered: string[] = [];
  await mockP8(page);
  await override(page, (p, method) => {
    if (p === 'me/confirmations') {
      return { body: { data: [confirmation('assistant_seat', 1), confirmation('delegation', 2)].filter((c) => !answered.some((a) => a.includes(`/${c.id}/`))) } };
    }
    if (method === 'POST' && p === 'assistant-seats/1/confirm') { answered.push(p); return { body: { confirmation: { ...confirmation('assistant_seat', 1), status: 'confirmed' } } }; }
    // The holder is no longer approved: the request stays, the words say why.
    if (method === 'POST' && p === 'delegations/2/confirm') return { status: 422, body: { error: { code: 'user_not_approved', message: 'Not approved.' } } };
    if (method === 'POST' && p === 'delegations/2/decline') { answered.push(p); return { body: { confirmation: { ...confirmation('delegation', 2), status: 'declined' } } }; }
    return null;
  });
  return { answered };
}

test.describe('p9 confirmations (L265)', () => {
  test.skip(!ENABLED, 'set P9_SHOTS=1');
  test.setTimeout(900_000);

  for (const { size, scheme } of LOOKS) {
    const look = async (page: Page) => {
      await page.setViewportSize({ width: Number(size), height: size === '1440' ? 1000 : 1400 });
      await page.emulateMedia({ colorScheme: scheme });
    };

    test(`the officer answers on Home and sees it in Staff ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      const { answered } = await officer(page);
      await page.goto('/dashboard');
      await expect(page.getByText('Waiting for your confirmation')).toBeVisible({ timeout: 240_000 });
      await shot(page, size, scheme, 'confirm-home');
      await page.goto('/staff');
      await expect(page.getByText('Waiting for your confirmation')).toBeVisible({ timeout: 120_000 });
      await shot(page, size, scheme, 'confirm-staff');

      await button(page, 'Confirm').first().click();
      const dialog = page.getByRole('dialog');
      await expect(dialog.getByText('It takes effect as soon as you confirm.', { exact: false })).toBeVisible();
      await shot(page, size, scheme, 'confirm-ask');
      await dialog.getByRole('button', { name: 'Confirm', exact: true }).click();
      await expect(page.getByText('Confirmed for Grace Namuli.')).toBeVisible();
      await expect(dialog).toHaveCount(0);

      // The card's own button, not the one of a dialog still closing.
      await page.locator('#root').getByRole('button', { name: 'Confirm', exact: true }).click();
      await page.getByRole('dialog').getByRole('button', { name: 'Confirm', exact: true }).click();
      await expect(page.getByText('no longer approved', { exact: false })).toBeVisible();
      await expect(dialog).toHaveCount(0);
      await shot(page, size, scheme, 'confirm-refused');
      await button(page, 'Decline').click();
      await page.getByRole('dialog').getByRole('button', { name: 'Decline', exact: true }).click();
      await expect(page.getByText('Declined for Pr. Ann Nambi.')).toBeVisible();
      expect(answered).toEqual(['assistant-seats/1/confirm', 'delegations/2/decline']);
    });

    test(`the IT admin's rows wait for the officer ${size} ${scheme}`, async ({ page }) => {
      await look(page);
      await mockAccounts(page);
      const sent: unknown[] = [];
      const seat = (id: number, name: string, state: string) => ({ id, assistant: { id, name }, officer: { name: 'Pr. Paul President' }, permissions: ['reports.view.all'], confirmation: state, lapses_at: soon, decided_at: null });
      const delegation = (id: number, name: string, state: string) => ({ id, user: { name }, form: null, scope_type: 'district', scope_id: null, expires_on: '2027-03-31', live: state === 'confirmed', revoked: false, confirmation: state, lapses_at: soon, decided_at: null });
      await override(page, (p, method, body, url) => {
        if (p === 'admin/assistants' && method === 'GET') return { body: { data: [seat(1, 'Grace Namuli', 'pending'), seat(2, 'Peter Okello', 'confirmed'), seat(3, 'Sarah Auma', 'declined'), seat(4, 'Tom Mugisha', 'lapsed')] } };
        if (p === 'admin/assistants' && method === 'POST') { sent.push(body); return { status: 201, body: { assistant: { id: 9, confirmation: 'pending' } } }; }
        if (p === 'admin/delegations' && method === 'GET') return { body: { data: [delegation(1, 'Pr. Ann Nambi', 'pending'), delegation(2, 'Pr. John Ssali', 'confirmed'), delegation(3, 'Pr. Sam Kato', 'declined')] } };
        if (p === 'admin/users' && url.searchParams.get('role') === 'president') {
          return { body: { data: [{ id: 70, name: 'Pr. Paul President', status: 'approved', roles: ['president'] }], meta: { current_page: 1, last_page: 1, per_page: 100, total: 1 } } };
        }
        if (p === 'admin/users' && url.searchParams.get('role')?.startsWith('executive')) return { body: { data: [], meta: { current_page: 1, last_page: 1, per_page: 100, total: 0 } } };
        return null;
      });
      await page.goto('/admin/teams?tab=assistants');
      await expect(page.getByText('Waiting for the officer')).toBeVisible({ timeout: 240_000 });
      await expect(page.getByText('Declined by the officer')).toBeVisible();
      await expect(page.getByText('Lapsed, not confirmed in time')).toBeVisible();
      await shot(page, size, scheme, 'teams-assistants-waiting');
      await page.getByRole('textbox', { name: /^Person/ }).fill('Ann');
      await page.getByRole('button', { name: /Pr\. Ann Nambi/ }).first().click();
      await expect(button(page, 'Add')).toBeDisabled();
      await button(page, 'Pr. Paul President').click();
      await button(page, 'Add').click();
      await expect.poll(() => sent[0]).toMatchObject({ user_id: 44, officer_user_id: 70 });

      await page.goto('/admin/teams?tab=delegations');
      await expect(page.getByText('Waiting for the officer', { exact: false }).first()).toBeVisible({ timeout: 120_000 });
      await expect(button(page, 'Withdraw')).toBeVisible();
      await button(page, 'Withdraw').scrollIntoViewIfNeeded();
      await shot(page, size, scheme, 'teams-delegations-waiting');
    });

    test(`publishing a changed due date asks who approved it ${size} ${scheme}`, async ({ page }) => {
      // The builder edits and publishes from 1024 px (L153).
      test.skip(size === '390', 'the builder is read-only on a phone');
      await look(page);
      await mockAccounts(page);
      const sent: unknown[] = [];
      await override(page, (p, method, body) => {
        if (p === 'me') return { body: { user: { ...USER, permissions: [...USER.permissions, 'form_audiences.manage'] } } };
        if (p === 'design/forms/youth_q') return { body: DETAIL_IN_REVIEW };
        if (p === 'design/forms/youth_q/impact') {
          return { body: { ...IMPACT, due_rule_changes: true, due_rule: { in_force: { type: 'days_after_end', days: 14 }, version: { type: 'days_after_end', days: 7 }, effective_from: '2027-01-01' } } };
        }
        if (p === 'design/forms/youth_q/publish' && method === 'POST') { sent.push(body); return { body: { version: 2, applies_from: null, applies_to: null, applies_to_current_period: false, moved_drafts: 0 } }; }
        return null;
      });
      await page.goto('/admin/forms/youth_q');
      await expect(page.getByText('In review').first()).toBeVisible({ timeout: 240_000 });
      await page.getByRole('button', { name: 'Publish' }).first().click();
      const dialog = page.getByRole('dialog');
      await expect(dialog.getByText('from 14 to 7 days', { exact: false })).toBeVisible();
      await expect(dialog.getByRole('button', { name: 'Publish', exact: true })).toBeDisabled();
      await dialog.getByRole('textbox', { name: /^Approved by \(/ }).fill('Executive Committee');
      await dialog.getByRole('textbox', { name: 'Minute or letter number' }).fill('EC 2026/14');
      await dialog.getByRole('textbox', { name: 'Date approved' }).fill('2026-12-01');
      await shot(page, size, scheme, 'publish-due-rule');
      await dialog.getByRole('button', { name: 'Publish', exact: true }).click();
      await expect.poll(() => sent[0]).toEqual({ approval: { by: 'Executive Committee', reference: 'EC 2026/14', on: '2026-12-01' } });
    });
  }
});
