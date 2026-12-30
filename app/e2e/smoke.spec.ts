import type { Page, APIRequestContext } from '@playwright/test';
import { expect, test } from './fixtures';
import { uiSignIn } from './second-step';

/**
 * Real-browser smoke: every route, every role, two viewports.
 * Fails on console errors, uncaught page errors, the Expo error overlay,
 * or non-2xx API responses other than expected 403/404s.
 * Dev server must run with E2E_API_BASE_URL set to match API below.
 */

const API = process.env.E2E_API_BASE_URL ?? 'http://127.0.0.1:8001/api/v1';

const USERS = {
  pastor: { id: 'test.pastor@example.test', pw: 'Pastor-Test1' },
  admin: { id: 'conference.admin@example.test', pw: 'Phase1-Throwaway1' },
  officer: { id: 'smoke.officer@example.test', pw: 'R5b-Smoke1' },
  departmental: { id: 'smoke.dept@example.test', pw: 'R5b-Smoke1' },
  zone_leader: { id: 'smoke.zl@example.test', pw: 'R5b-Smoke1' },
} as const;

type Role = keyof typeof USERS;

const COMMON_ROUTES = [
  '/dashboard',
  '/forms',
  '/reports',
  '/notifications',
  '/announcements',
  '/approvals',
  '/churches',
  '/backups',
  '/profile',
  '/union-reports',
  // Anyone but the IT admin is sent Home from these.
  '/admin',
  '/admin/users',
  '/admin/forms',
];

/** The IT admin's menu (L250.3): the console as Home, then Churches, Staff and Announcements. No report pages. */
const ADMIN_ROUTES = [
  '/dashboard',
  '/churches',
  '/staff',
  '/announcements',
  '/notifications',
  '/profile',
  '/admin',
  '/admin/approvals',
  '/admin/deletion-requests',
  '/admin/users',
  '/admin/postings',
  '/admin/edit-requests',
  '/admin/teams',
  '/admin/structure',
  '/admin/settings',
  '/admin/reporting',
  '/admin/reference',
  '/admin/translations',
  '/admin/terminology',
  '/admin/forms',
  '/admin/forms/district_monthly',
  '/admin/security',
  '/admin/audit',
  '/admin/backups',
  '/admin/status',
  '/admin/system?tab=import',
  '/admin/support',
  '/admin/interventions',
];

const ROLE_ROUTES: Record<Role, string[]> = {
  pastor: COMMON_ROUTES,
  admin: ADMIN_ROUTES,
  officer: COMMON_ROUTES,
  departmental: COMMON_ROUTES,
  zone_leader: COMMON_ROUTES,
};

function watch(page: Page): string[] {
  const problems: string[] = [];
  page.on('console', (msg) => {
    if (msg.type() === 'error') problems.push(`console.error: ${msg.text().slice(0, 300)}`);
  });
  page.on('pageerror', (err) => problems.push(`pageerror: ${String(err).slice(0, 300)}`));
  page.on('response', (res) => {
    const url = res.url();
    if (url.startsWith(API) && res.status() >= 400 && res.status() !== 403 && res.status() !== 404) {
      problems.push(`API ${res.status()} ${url.replace(API, '')}`);
    }
  });
  page.on('requestfailed', (req) => {
    const url = req.url();
    const err = req.failure()?.errorText ?? '';
    // ERR_ABORTED = in-flight request cancelled by route navigation — benign.
    if (err.includes('ERR_ABORTED') || url.includes('favicon') || url.startsWith('data:')) return;
    problems.push(`requestfailed: ${err} ${url.slice(0, 200)}`);
  });
  return problems;
}

async function settle(page: Page, ms = 900): Promise<void> {
  await page.waitForLoadState('domcontentloaded');
  await page.waitForTimeout(ms);
}

async function login(page: Page, role: Role): Promise<void> {
  await uiSignIn(page, USERS[role].id, USERS[role].pw);
  await settle(page);
}

async function apiGet(request: APIRequestContext, token: string, path: string) {
  const res = await request.get(`${API}/${path}`, {
    headers: { Authorization: `Bearer ${token}` },
    // `php -S` answers one request at a time: this waits behind what the open page is loading.
    timeout: 180_000,
  });
  return res.ok() ? res.json() : null;
}

async function tokenOf(page: Page): Promise<string> {
  const token = await page.evaluate(() => window.localStorage.getItem('auth.token'));
  if (!token) throw new Error('no auth token');
  return token;
}


type FieldDef = { key: string; type?: string; calc?: string; read_only?: boolean; options?: { value: string }[] };
type SectionDef = {
  key: string;
  layout?: string;
  review_panel?: boolean;
  fields?: FieldDef[];
  items?: FieldDef[];
  rows?: ({ key?: string; type?: string } & FieldDef)[];
  columns?: FieldDef[];
};

function fieldValue(f: FieldDef): unknown {
  switch (f.type) {
    case 'text': return 'Smoke';
    case 'long_text': return 'Smoke test';
    case 'date': return '2026-01-05';
    case 'yes_no': return true;
    case 'declaration': return true;
    case 'single_choice': return f.options?.[0]?.value ?? null;
    case 'multi_choice': return f.options?.length ? [f.options[0].value] : [];
    default: return 7;
  }
}

const fillable = (f: FieldDef) => !f.calc && !f.read_only && f.type !== 'auto' && f.type !== 'calculated' && f.type !== 'attachment';

/** Overlay sample values onto existing answers so every required input is non-blank. */
function mergeFill(answers: Record<string, unknown>, definition: { sections: unknown[] }): Record<string, unknown> {
  const out: Record<string, any> = JSON.parse(JSON.stringify(answers ?? {}));
  for (const raw of (definition.sections ?? []) as SectionDef[]) {
    const sec = raw;
    if (sec.review_panel || !sec.key) continue;
    const layout = sec.layout ?? 'fields';
    if (layout === 'blocks' || layout === 'repeating_table') continue; // structure kept as-is
    if (['fields', 'narrative', 'declaration', 'two_column_items', 'table'].includes(layout)) {
      const fields = [
        ...(sec.fields ?? []),
        ...(sec.items ?? []),
        ...(sec.rows ?? []).filter((r) => r.type !== 'heading' && r.type !== 'blank'),
      ];
      for (const f of fields) {
        if (!fillable(f)) continue;
        const cur = (out[sec.key] ??= {})[f.key];
        if (cur === undefined || cur === null || cur === '' || cur === false) (out[sec.key] as any)[f.key] = fieldValue(f);
      }
    } else {
      // matrix/table/church_table: cell = answers[sec][rowKey][col]; row keys come
      // from existing answers (church_table) or the definition's rows.
      const cols = (sec.columns ?? sec.rows ?? []).filter((c) => fillable(c as FieldDef));
      const existing = (out[sec.key] ??= {});
      const rowKeys = Object.keys(existing).filter((k) => !k.startsWith('_') && k !== '_totals');
      const defRows = (sec.rows ?? []).filter((r) => r.key && r.type !== 'heading' && r.type !== 'blank').map((r) => r.key as string);
      for (const rk of rowKeys.length ? rowKeys : defRows) {
        const row = ((existing as any)[rk] ??= {});
        if (typeof row !== 'object' || row === null) continue;
        for (const c of cols) {
          const ck = (c as FieldDef).key;
          if (row[ck] === undefined || row[ck] === null || row[ck] === '') row[ck] = fieldValue(c as FieldDef);
        }
      }
    }
  }
  return out;
}

async function visitRoutes(page: Page, routes: string[]): Promise<string[]> {
  const problems = watch(page);
  const failures: string[] = [];
  for (const route of routes) {
    const mark = problems.length;
    await page.goto(route, { waitUntil: 'domcontentloaded' });
    await settle(page, 1200);
    const overlay = await page.locator('text=/something went wrong|error boundary/i').count();
    // The translations page lists the English strings, the error message among them.
    if (overlay > 0 && route !== '/admin/translations') problems.push('error overlay text rendered');
    const newProblems = problems.slice(mark);
    problems.length = mark;
    if (newProblems.length) failures.push(`${route}:\n  ${newProblems.join('\n  ')}`);
  }
  return failures;
}

for (const role of Object.keys(USERS) as Role[]) {
  test.describe(role, () => {
    test(`visits all routes (${role})`, async ({ page, request }) => {
      await login(page, role);
      const token = await tokenOf(page);

      const routes = [...ROLE_ROUTES[role]];

      if (role === 'admin') {
        // L241 to L244: the IT admin is given no report.
        const listed = (await apiGet(request, token, 'submissions?per_page=5')) as { data?: unknown[] } | null;
        expect(listed?.data ?? [], 'the IT admin is listed no report').toEqual([]);
      } else {
        // Dynamic routes: a fillable submission and a viewable report.
        const myFormsRes = await apiGet(request, token, 'my/forms');
        const fillable = (myFormsRes as { data?: { submission_id?: number }[] } | null)?.data?.find(
          (i) => i.submission_id,
        );
        if (fillable?.submission_id) {
          routes.push(`/(app)/forms/${fillable.submission_id}`, `/(app)/forms/${fillable.submission_id}/preview`);
        }
        const reports = await apiGet(request, token, 'submissions?per_page=5');
        const report = (reports as { data?: { id: number }[] } | null)?.data?.[0];
        if (report?.id) routes.push(`/(app)/reports/${report.id}`);
      }

      const failures = await visitRoutes(page, routes);
      expect(failures, `route failures for ${role}`).toEqual([]);
    });
  });
}

test.describe('public routes', () => {
  test('login, register, pending render', async ({ page }) => {
    const problems = watch(page);
    for (const route of ['/', '/login', '/register']) {
      await page.goto(route, { waitUntil: 'domcontentloaded' });
      await settle(page, 800);
    }
    expect(problems).toEqual([]);
  });
});

test.describe('core flow', () => {
  test('pastor fills → autosaves → previews → submits; the secretary returns; pastor sees note', async ({
    page,
    request,
  }, testInfo) => {
    // Looking for a report that can be sent asks the API many things, one at a time.
    test.setTimeout(900_000);
    test.skip(testInfo.project.name !== 'desktop', 'flow runs once on desktop');

    // --- Pastor: open a fillable form ---
    await login(page, 'pastor');
    const pastorToken = await tokenOf(page);
    const myFormsRes = await apiGet(request, pastorToken, 'my/forms');
    const myForms = (myFormsRes as {
      data?: { form: { key: string }; period: { id: number }; submission_id?: number; display_status: string }[];
    } | null)?.data;
    expect(myForms?.length, 'pastor has at least one fillable form').toBeGreaterThan(0);

    // Only forms the Executive Secretary receives, so that the report can be returned by them.
    const received = (i: { form: { key: string } }) => ['district_monthly', 'secretary_stats_q'].includes(i.form.key);
    // Prefer a not-started item (creates a fresh draft); else a returned/draft one.
    // Pick a draft whose form actually has fillable scalar/matrix fields.
    const candidates = [
      ...myForms!.filter((i) => i.submission_id && i.display_status !== 'submitted' && i.display_status !== 'approved'),
      ...myForms!.filter((i) => !i.submission_id),
    ].filter(received);
    let subId = 0;
    for (const cand of candidates) {
      if (!cand.submission_id) {
        const res = await request.post(`${API}/forms/${cand.form.key}/periods/${cand.period.id}/draft`, {
          headers: { Authorization: `Bearer ${pastorToken}` },
        });
        if (!res.ok()) continue;
        cand.submission_id = (await res.json()).submission.id;
      }
      const sub = (await apiGet(request, pastorToken, `submissions/${cand.submission_id}`)) as {
        submission: { answers: Record<string, unknown>; definition: { sections: unknown[] } };
      } | null;
      if (!sub) continue;
      const filled = mergeFill(sub.submission.answers ?? {}, sub.submission.definition);
      if (Object.keys(filled).length === 0) continue;
      const put = await request.put(`${API}/submissions/${cand.submission_id}`, {
        headers: { Authorization: `Bearer ${pastorToken}` },
        data: { answers: filled, na_flags: {} },
      });
      if (!put.ok()) continue;
      const prev = await request.post(`${API}/submissions/${cand.submission_id}/preview`, {
        headers: { Authorization: `Bearer ${pastorToken}` },
      });
      const pv = (await prev.json()) as {
        completeness?: { missing?: string[] };
        violations?: { severity: string }[];
      };
      if ((pv.completeness?.missing?.length ?? 1) === 0 && !(pv.violations ?? []).some((v) => v.severity === 'error') && cand.submission_id != null) {
        subId = cand.submission_id;
        break;
      }
    }
    if (!subId) {
      test.skip(true, 'no cleanly-submittable form available for pastor');
      return;
    }

    // UI: open the draft, type into a text field, autosave shows "Saved".
    await page.goto(`/(app)/forms/${subId}`);
    // The top-bar search box is also an <input> — wait for a real form field.
    const formBox = 'input:not([readonly]):not([aria-label="Search"]):not([placeholder*="Search"])';
    await page.locator(formBox).first().waitFor({ state: 'visible', timeout: 90_000 });
    await page.waitForTimeout(800);
    const firstBox = page.locator(formBox).first();
    // fill() skips hit-target checks — church_table cells sit under sticky overlays.
    // A value the draft does not hold yet: a run before may have left 77, and nothing is saved then.
    await firstBox.fill((await firstBox.inputValue()) === '77' ? '78' : '77');
    await expect(page.getByText(/Saved (\d|· synced)/i).first()).toBeVisible({ timeout: 30_000 });

    await page.getByRole('button', { name: /Preview & submit/i }).click();
    // Warnings appear only after the preview API call returns — wait for the
    // actions row ("Back to form") which renders with the result.
    await page.getByRole('button', { name: /Back to form/i }).waitFor({ state: 'visible', timeout: 60_000 });
    await settle(page, 500);

    // Acknowledge any warning checkboxes, then submit.
    const checks = page.getByRole('checkbox');
    for (let i = 0; i < (await checks.count()); i++) {
      await checks.nth(i).click();
    }
    const submitBtn = page.getByRole('button', { name: /Submit report/i });
    try {
      await expect(submitBtn).toBeEnabled({ timeout: 15_000 });
    } catch (e) {
      const body = (await page.locator('body').innerText()).slice(0, 1500);
      throw new Error(`submit disabled; page text: ${body}`, { cause: e });
    }
    await submitBtn.click();
    // submit() re-runs the full form evaluation server-side (~20s on a dev box).
    await expect(page.getByText(/^Submitted$/i).first()).toBeVisible({ timeout: 90_000 });

    // --- The Executive Secretary sends it back with a note ---
    await login(page, 'officer');
    const officerToken = await tokenOf(page);
    const subRes = (await apiGet(request, officerToken, `submissions/${subId}`)) as {
      submission?: { status?: string };
    } | null;
    if (subRes?.submission?.status === 'submitted') {
      await page.goto(`/(app)/reports/${subId}`);
      const sendBack = page.getByRole('button', { name: /Send back/i }).first();
      await sendBack.waitFor({ state: 'visible', timeout: 60_000 });
      await sendBack.click();
      const noteBox = page.locator('textarea, input[role="textbox"]').last();
      await noteBox.waitFor({ state: 'visible', timeout: 15_000 });
      await noteBox.click();
      await noteBox.pressSequentially('Please double-check the totals.', { delay: 5 });
      await page.getByRole('button', { name: /^Send back$/i }).last().click();
      await page.waitForTimeout(1000);
    } else {
      throw new Error(`submission not submitted (status: ${subRes?.submission?.status})`);
    }

    // --- The IT admin reaches no report content (L241 to L244) ---
    await login(page, 'admin');
    const adminToken = await tokenOf(page);
    const refused = await request.get(`${API}/submissions/${subId}`, { headers: { Authorization: `Bearer ${adminToken}`, Accept: 'application/json' } });
    expect([403, 404], 'the IT admin opens no report').toContain(refused.status());
    await page.goto(`/(app)/reports/${subId}`);
    await settle(page, 2000);
    await expect(page.getByText(/double-check the totals/i)).toHaveCount(0);
    await expect(page.getByRole('button', { name: /Send back/i })).toHaveCount(0);

    // --- Pastor: sees the note ---
    await login(page, 'pastor');
    await page.goto(`/(app)/forms/${subId}`);
    await expect(page.getByText(/double-check the totals/i).first()).toBeVisible({ timeout: 60_000 });
  });
});
