import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import type { APIRequestContext, Locator, Page } from '@playwright/test';

import { expect, test } from './fixtures';

/**
 * Phase 5 end to end against a real API and database (never production; the scratch DB is migrated and
 * seeded with DatabaseSeeder, ChurchRegisterSeeder and DemoDataSeeder: every account has the password demo123).
 *
 * A director requests a form and attaches a PDF -> the IT admin accepts, creates the form, drags a section and
 * a field with the mouse and adds another with the keyboard path, sets labels and a calculated field, sees
 * the three previews, submits for review -> the director reviews and approves -> the IT admin publishes ->
 * a pastor fills and sends the form and downloads its PDF. Then the phone checks (read-only builder, approve).
 *
 * Skipped unless P5_E2E=1. Run (from app/):
 *   P5_E2E=1 E2E_BASE_URL=http://127.0.0.1:8132 E2E_API_BASE_URL=http://127.0.0.1:8131/api/v1 \
 *     npx playwright test e2e/p5-builder.spec.ts --project=desktop
 * The tests share a flow (state in a temp file) and run in order. Re-run one stage with --grep after fixing it.
 */
const ENABLED = !!process.env.P5_E2E;
const API = process.env.E2E_API_BASE_URL ?? 'http://127.0.0.1:8001/api/v1';
const PASSWORD = process.env.P5_PASSWORD ?? 'demo123';
const WHO = { director: 'youth@cuc.org', admin: 'admin@cuc.org', pastor: 'joy.kavuma@cuc.org' } as const;
const SHOTS = process.env.P5_E2E_SHOTS ?? path.resolve(__dirname, '../../design/p5/e2e');
const STATE_FILE = path.join(os.tmpdir(), 'p5-builder-e2e.json');

type State = { suffix: string; key: string; title: string; requestId?: number; versionId?: number; submissionId?: number };
const loadState = (): State => {
  if (!process.env.P5_RESUME && !fs.existsSync(STATE_FILE)) return fresh();
  if (process.env.P5_RESUME || fs.existsSync(STATE_FILE)) {
    try { return JSON.parse(fs.readFileSync(STATE_FILE, 'utf8')) as State; } catch { /* start again */ }
  }
  return fresh();
};
function fresh(): State {
  const suffix = Date.now().toString(36);
  return { suffix, key: `youth_camp_${suffix}`, title: `Youth camp report ${suffix}` };
}
const saveState = (s: State) => fs.writeFileSync(STATE_FILE, JSON.stringify(s));
let S: State = fresh();

async function tokenFor(request: APIRequestContext, identifier: string): Promise<string> {
  const res = await request.post(`${API}/auth/login`, { data: { identifier, password: PASSWORD, device_name: 'p5-e2e' }, headers: { Accept: 'application/json' } });
  expect(res.status(), `sign-in as ${identifier}`).toBe(200);
  return (await res.json()).token as string;
}

/** Signs a role in by putting its token where the app reads it, then opens the route. */
async function openAs(page: Page, request: APIRequestContext, who: keyof typeof WHO, route: string) {
  const token = await tokenFor(request, WHO[who]);
  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  await page.evaluate((t) => window.localStorage.setItem('auth.token', t), token);
  await page.goto(route, { waitUntil: 'domcontentloaded' });
  return token;
}

async function api(request: APIRequestContext, token: string, p: string) {
  const res = await request.get(`${API}/${p}`, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
  return { status: res.status(), json: res.status() === 200 && (res.headers()['content-type'] ?? '').includes('json') ? await res.json() : null, body: res };
}

const shot = (page: Page, name: string) => page.screenshot({ path: path.join(SHOTS, `${name}.png`) });

/** A minimal PDF file for the paper scan. */
function paperPdf(): string {
  const file = path.join(os.tmpdir(), 'p5-paper-form.pdf');
  fs.writeFileSync(file, '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n');
  return file;
}

/**
 * The text of a PDF through `pdftotext` (poppler), or null when the tool is not installed: dompdf subsets its fonts, so the
 * title is not readable from the file's bytes.
 */
function pdfText(file: string): string | null {
  try {
    return execFileSync('pdftotext', ['-layout', file, '-'], { encoding: 'utf8', maxBuffer: 20_000_000 });
  } catch {
    return null;
  }
}

/** The centre of an element, for the mouse. */
async function centre(loc: Locator) {
  await loc.scrollIntoViewIfNeeded();
  const b = await loc.boundingBox();
  if (!b) throw new Error('element has no box');
  return { x: b.x + b.width / 2, y: b.y + b.height / 2 };
}

/** Mouse drag in steps: press, move a little to start the gesture, then travel to the target and release. */
async function dragTo(page: Page, from: Locator, to: Locator, dy = 0) {
  const a = await centre(from);
  const b = await centre(to);
  await page.mouse.move(a.x, a.y);
  await page.mouse.down();
  await page.mouse.move(a.x + 6, a.y + 6, { steps: 3 });
  await page.mouse.move(b.x, b.y + dy, { steps: 14 });
  await page.waitForTimeout(150);
  await page.mouse.up();
  await page.waitForTimeout(250);
}

test.describe.serial('p5 builder end to end', () => {
  test.skip(!ENABLED, 'set P5_E2E=1 (needs an API on a scratch database)');
  test.setTimeout(480_000);

  test.beforeAll(() => {
    fs.mkdirSync(SHOTS, { recursive: true });
    // The phone tests follow the desktop flow on the form it made, so they read its state.
    S = process.env.P5_RESUME || test.info().project.name === 'phone' ? loadState() : fresh();
    saveState(S);
  });

  test.afterEach(async ({ page }, info) => {
    if (info.status !== info.expectedStatus) await page.screenshot({ path: path.join(SHOTS, `FAILED-${info.title.replace(/\W+/g, '-')}.png`) }).catch(() => undefined);
  });

  test('1. a director requests a new form and attaches the paper form (PDF)', async ({ page, request }) => {
    test.skip(test.info().project.name !== 'desktop');
    await page.setViewportSize({ width: 1440, height: 1000 });
    const token = await openAs(page, request, 'director', '/requests/forms/new');
    await page.getByLabel('Title', { exact: true }).fill(S.title);
    await page.getByLabel('Details', { exact: true }).fill('The paper form for the youth camp is attached. Two numbers: campers and leaders; the total is their sum.');
    page.on('filechooser', (fc) => { void fc.setFiles(paperPdf()); });
    await page.getByRole('button', { name: 'Add a photo or file' }).click();
    await expect(page.getByText('p5-paper-form.pdf')).toBeVisible();
    await page.getByRole('button', { name: /^(Done|Send the request)$/ }).click();
    await expect(page.getByText(S.title).first()).toBeVisible();
    const list = await api(request, token, 'form-requests');
    const mine = (list.json.data as { id: number; title: string; files?: unknown[] }[]).find((r) => r.title === S.title);
    expect(mine, 'the request is listed for the director').toBeTruthy();
    expect(mine!.files).toHaveLength(1);
    S.requestId = mine!.id;
    saveState(S);
    await shot(page, '01-director-request');
  });

  test('2. the IT admin accepts the request and creates the form', async ({ page, request }) => {
    test.skip(test.info().project.name !== 'desktop');
    await page.setViewportSize({ width: 1440, height: 1000 });
    await openAs(page, request, 'admin', '/admin/forms');
    const card = page.getByText(`#${S.requestId} ${S.title}`).locator('xpath=ancestor::*[.//*[@role="button"]][1]');
    await expect(card).toBeVisible();
    // R1: the IT admin can open the paper scan the director attached (the file is read through the API with the bearer token).
    const download = page.waitForEvent('download');
    await card.getByRole('link', { name: /p5-paper-form\.pdf/ }).click();
    expect((await download).suggestedFilename()).toBe('p5-paper-form.pdf');
    await card.getByRole('button', { name: 'Accept' }).click();
    await expect(card.getByText(/Being built/)).toBeVisible();
    await card.getByRole('button', { name: 'Create the form' }).click();
    await page.getByLabel('Key (a-z, 0-9, _)').fill(S.key);
    await page.getByRole('radio', { name: 'Blank' }).click();
    await page.getByRole('button', { name: 'Create form', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`/admin/forms/${S.key}$`));
    await expect(page.getByRole('button', { name: 'Save draft' })).toBeVisible({ timeout: 60_000 });
    await shot(page, '02-builder-empty');
  });

  test('3. the IT admin builds the form, previews it and submits it for review', async ({ page, request }) => {
    test.skip(test.info().project.name !== 'desktop');
    await page.setViewportSize({ width: 1440, height: 1000 });
    await openAs(page, request, 'admin', `/admin/forms/${S.key}`);
    await expect(page.getByRole('button', { name: 'Save draft' })).toBeVisible({ timeout: 60_000 });

    // Mouse: drag the "Fields" section tile onto the Report section; a new section lands before it.
    const sectionCount = () => page.getByTestId('drag-handle').count();
    const before = await sectionCount();
    const tile = page.getByRole('button', { name: /^Fields\. / });
    const target = page.getByRole('button', { name: 'Report', exact: true }).first();
    await dragTo(page, tile, target, -4);
    await expect.poll(sectionCount).toBeGreaterThan(before);
    await shot(page, '03-section-dropped');
    await page.getByLabel('Title (English)').fill('Camp numbers');

    // Mouse: drag the "Whole number" tile into the empty new section.
    const drop = page.getByText('Drop here or use Add').first();
    await dragTo(page, page.getByRole('button', { name: /^Whole number\. / }), drop);
    await expect(page.getByText('Drop here or use Add')).toHaveCount(0);
    // a drag must add exactly one field (a release over the tile is not a click)
    await expect(page.getByRole('button', { name: 'New field' })).toHaveCount(1);
    await shot(page, '04-field-dropped');
    await page.getByLabel('Key', { exact: true }).fill('campers');
    await page.getByLabel('Label (English)').fill('Campers');

    // Mouse: drag a second "Whole number" tile onto the lower half of Campers; it lands after it.
    await page.waitForTimeout(400);
    await dragTo(page, page.getByRole('button', { name: /^Whole number\. / }), page.getByRole('button', { name: 'Campers', exact: true }).first(), 40);
    await expect(page.getByRole('button', { name: 'New field' })).toHaveCount(1);
    await page.getByLabel('Key', { exact: true }).fill('leaders');
    await page.getByLabel('Label (English)').fill('Leaders');

    // Keyboard only: focus the "Calculated" palette tile and press Enter; the field is added after the selected one
    // and the focus stays on the tile (it does not fall to the page).
    const calcTile = page.getByRole('button', { name: /^Calculated\. / });
    await calcTile.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('button', { name: 'New field' })).toHaveCount(1);
    await expect(calcTile).toBeFocused();
    await page.getByLabel('Key', { exact: true }).fill('camp_total');
    await page.getByLabel('Label (English)').fill('Total at camp');
    await page.getByLabel('Formula (calc)').fill('$campers + $leaders');
    await expect(page.getByText(/≈/).first()).toBeVisible();
    const order = async () => (await page.getByRole('button', { name: /^(Campers|Leaders|Total at camp)/ }).allTextContents()).map((x) => x.split('—')[0]);
    const focusedName = () => page.evaluate(() => document.activeElement?.getAttribute('aria-label') ?? '');
    // The toolbar buttons do what a drag does: "Move up" really moves the field ...
    await page.getByRole('button', { name: 'Move up' }).first().click();
    expect(await order()).toEqual(['Campers', 'Total at camp', 'Leaders']);
    // ... and the focus stays on the toolbar of the moved field (R7), so the keyboard can go on: Tab to "Move down", Enter.
    await expect.poll(focusedName).toBe('Move up');
    await page.keyboard.press('Tab');
    await expect.poll(focusedName).toBe('Move down');
    await page.keyboard.press('Enter');
    expect(await order()).toEqual(['Campers', 'Leaders', 'Total at camp']);
    // The field is now last, so "Move down" is disabled and the focus falls back to the nearest enabled button.
    await expect.poll(focusedName).toBe('Move up');
    // "Move to section..." opens a picker; when it closes the focus must come back to the moved field's toolbar (R7),
    // not fall to the page, so the keyboard can move it straight back.
    const pickSection = async (name: string) => {
      await page.getByRole('dialog').getByText(new RegExp(`^${name}$`, 'i')).click();
      await expect(page.getByRole('dialog')).toHaveCount(0);
      await expect.poll(focusedName).toBe('Move to section...');
    };
    await page.getByRole('button', { name: 'Move to section...' }).first().click();
    await pickSection('Report');
    await page.keyboard.press('Enter'); // the keyboard goes on from where the focus is: back to the first section
    await pickSection('Camp numbers');
    expect(await order()).toEqual(['Campers', 'Leaders', 'Total at camp']);
    await shot(page, '05-calc-set');

    // Save: the server's structural checks answer with the issues (none here).
    await page.getByRole('button', { name: 'Save draft' }).click();
    await expect(page.getByText('Draft saved', { exact: false }).first()).toBeVisible();
    await expect(page.getByRole('button', { name: 'Submit for review' })).toBeEnabled();

    // Settings: the owner came from the request; the Sent to and Seen by ticks are there.
    await page.getByRole('radio', { name: 'Settings' }).click();
    await expect(page.getByText('Sent to').first()).toBeVisible();
    await shot(page, '06-settings');

    // The three previews: phone, PC and paper, with sample answers only.
    await page.getByRole('radio', { name: 'Preview' }).click();
    await expect(page.getByText('Sample answers only', { exact: false })).toBeVisible();
    await expect(page.getByText('Camp numbers').first()).toBeVisible({ timeout: 60_000 });
    await page.waitForTimeout(1500);
    await shot(page, '07-previews');

    // Submit for review, linked to the director's request.
    await page.getByRole('button', { name: 'Submit for review' }).first().click();
    await page.getByRole('dialog').getByRole('button', { name: 'Submit for review' }).click();
    await expect(page.getByRole('button', { name: 'Withdraw from review' })).toBeVisible({ timeout: 60_000 });
    await shot(page, '08-submitted');
    const token = await tokenFor(request, WHO.admin);
    const detail = await api(request, token, `design/forms/${S.key}`);
    expect(detail.json.draft.state).toBe('in_review');
    S.versionId = detail.json.draft.id as number;
    saveState(S);
    // While the version is in review the builder cannot be edited.
    await expect(page.getByText('is in review with the owner', { exact: false }).first()).toBeVisible();
  });

  test('4. the director opens the review, checks the previews and approves', async ({ page, request }) => {
    test.skip(test.info().project.name !== 'desktop');
    await page.setViewportSize({ width: 1440, height: 1000 });
    await openAs(page, request, 'director', '/requests/forms');
    await page.getByRole('button', { name: new RegExp(`^${S.title}: `) }).click();
    await expect(page).toHaveURL(/\/reviews\/forms\/\d+$/);
    await expect(page.getByText('What changes', { exact: false }).first()).toBeVisible({ timeout: 60_000 });
    await shot(page, '09-review-summary');
    await page.getByRole('radio', { name: 'Preview' }).click();
    await expect(page.getByText('Camp numbers').first()).toBeVisible({ timeout: 60_000 });
    await page.waitForTimeout(1200);
    await shot(page, '10-review-preview');
    await page.getByRole('radio', { name: 'Summary' }).click();
    await page.getByRole('button', { name: 'Approve' }).click();
    await expect(page.getByText('Approved. The IT admin can now publish it.')).toBeVisible({ timeout: 60_000 });
    await shot(page, '11-review-approved');
  });

  test('5. the IT admin publishes the approved version', async ({ page, request }) => {
    test.skip(test.info().project.name !== 'desktop');
    await page.setViewportSize({ width: 1440, height: 1000 });
    const token = await openAs(page, request, 'admin', `/admin/forms/${S.key}`);
    await expect(page.getByRole('button', { name: 'Publish' }).first()).toBeEnabled({ timeout: 60_000 });
    await page.getByRole('button', { name: 'Publish' }).first().click();
    await shot(page, '12-publish-dialog');
    await page.getByRole('dialog').getByRole('button', { name: 'Publish' }).click();
    // The state, not the toast that flashes: the header says "published v1" and the API holds version 1 (R10).
    await expect(page.getByText(/published v1/i).first()).toBeVisible({ timeout: 60_000 });
    await expect.poll(async () => (await api(request, token, `design/forms/${S.key}`)).json.published_version, { timeout: 60_000 }).toBe(1);
    const detail = await api(request, token, `design/forms/${S.key}`);
    expect(detail.json.published_version).toBe(1);
    await shot(page, '13-published');
  });

  test('6. a pastor fills and sends the new form, then downloads its PDF', async ({ page, request }) => {
    test.skip(test.info().project.name !== 'desktop');
    await page.setViewportSize({ width: 1440, height: 1000 });
    const token = await openAs(page, request, 'pastor', '/forms');
    const card = page.getByText(new RegExp(`^${S.title} · `)).locator('xpath=ancestor::*[.//*[@role="button"]][1]');
    await expect(card).toBeVisible({ timeout: 60_000 });
    await shot(page, '14-pastor-forms');
    await card.getByRole('button', { name: /^(Start report|Continue)$/ }).click();
    await expect(page).toHaveURL(/\/forms\/\d+$/, { timeout: 60_000 });
    S.submissionId = Number(page.url().split('/').pop());
    saveState(S);
    const campers = page.getByLabel('Campers');
    await expect(campers).toBeVisible({ timeout: 60_000 });
    await campers.fill('40');
    await page.getByLabel('Leaders').fill('6');
    await expect(page.getByText('46', { exact: true }).first()).toBeVisible();
    await shot(page, '15-pastor-fill');
    const saved = page.waitForResponse((r) => r.request().method() === 'PUT' && r.url().includes('/submissions/'), { timeout: 30_000 });
    await page.locator('textarea').first().fill(`The camp was held at Mukono with prayer, study and games (${Date.now()}).`);
    expect((await saved).status(), 'the autosave is accepted').toBe(200);
    await shot(page, '16-pastor-fill-2');

    // Preview, then send.
    await page.getByRole('button', { name: /Preview & submit/i }).click();
    await page.getByRole('button', { name: /Back to form/i }).waitFor({ state: 'visible', timeout: 60_000 });
    const checks = page.getByRole('checkbox');
    await checks.first().waitFor({ state: 'visible', timeout: 30_000 });
    for (let i = 0; i < (await checks.count()); i++) await checks.nth(i).click();
    await shot(page, '17-pastor-preview');
    const send = page.getByRole('button', { name: /Submit report/i });
    await expect(send).toBeEnabled({ timeout: 30_000 });
    await send.click();
    await expect(page.getByText(/^Submitted$/i).first()).toBeVisible({ timeout: 90_000 });
    await shot(page, '18-pastor-sent');

    // The PDF: %PDF at the start, the form's title inside, and no "late" or "on time" (D53).
    const res = await request.get(`${API}/submissions/${S.submissionId}/pdf`, { headers: { Authorization: `Bearer ${token}` } });
    expect(res.status()).toBe(200);
    const body = await res.body();
    expect(body.subarray(0, 5).toString('latin1')).toBe('%PDF-');
    expect(body.length).toBeGreaterThan(3000);
    fs.mkdirSync(SHOTS, { recursive: true });
    fs.writeFileSync(path.join(SHOTS, 'report.pdf'), body);
    const text = pdfText(path.join(SHOTS, 'report.pdf'));
    if (text === null) test.info().annotations.push({ type: 'note', description: 'pdftotext is not installed: the title and D53 text checks were skipped' });
    else {
      expect(text.toLowerCase().includes(S.title.toLowerCase()), 'the PDF carries the form title').toBe(true);
      expect(/\b(late|on time|overdue)\b/i.test(text), 'the PDF never says late, on time or overdue (D53)').toBe(false);
    }
  });
  test('7. phone (390): the builder is read-only', async ({ page, request }) => {
    test.skip(test.info().project.name !== 'phone');
    expect(S.requestId, 'run the desktop flow first (it makes the form)').toBeTruthy();
    await openAs(page, request, 'admin', `/admin/forms/${S.key}`);
    await expect(page.getByText('Open on a computer to edit', { exact: false })).toBeVisible({ timeout: 60_000 });
    // No edit controls: no Save draft, Submit, Publish, palette tiles, drag handles or toolbar buttons.
    for (const name of ['Save draft', 'Submit for review', 'Discard', 'Move up', 'Move down']) await expect(page.getByRole('button', { name })).toHaveCount(0);
    await expect(page.getByRole('button', { name: /^Whole number\. / })).toHaveCount(0);
    await expect(page.getByTestId('drag-handle')).toHaveCount(0);
    await expect(page.getByRole('radio', { name: 'Settings' })).toHaveCount(0);
    await shot(page, '19-phone-builder-readonly');
    await page.getByRole('radio', { name: 'Preview' }).click();
    await expect(page.getByText('Camp numbers').first()).toBeVisible({ timeout: 60_000 });
    await page.getByRole('radio', { name: 'History' }).click();
    await expect(page.getByText(/Version 1|v1/).first()).toBeVisible();
  });

  test('8. phone (390): the director reads a change and approves it on the review screen', async ({ page, request }) => {
    test.skip(test.info().project.name !== 'phone');
    expect(S.requestId, 'run the desktop flow first (it makes the form)').toBeTruthy();
    // A change to the published form, made through the API the builder uses: a new description, sent for the owner's review.
    const admin = await tokenFor(request, WHO.admin);
    const headers = { Authorization: `Bearer ${admin}`, Accept: 'application/json', 'Content-Type': 'application/json' };
    const detail = await (await request.get(`${API}/design/forms/${S.key}`, { headers })).json();
    // A re-run finds the earlier change still in review: take it back first.
    if (detail.draft?.state === 'in_review') await request.post(`${API}/design/forms/${S.key}/withdraw-review`, { headers, data: {} });
    const def = JSON.parse(JSON.stringify(detail.published.definition));
    def.description = { en: `Phone review change ${S.suffix}`, lg: null };
    const put = await request.put(`${API}/design/forms/${S.key}/draft`, { headers, data: { definition: def } });
    expect(put.status(), 'the draft saves').toBe(200);
    const sub = await request.post(`${API}/design/forms/${S.key}/submit-review`, { headers, data: {} });
    expect(sub.status(), 'the change goes to review').toBe(200);

    await openAs(page, request, 'director', '/requests/forms');
    await page.getByRole('button', { name: new RegExp(`^${S.title}: `) }).click();
    await expect(page.getByText('What changes', { exact: false }).first()).toBeVisible({ timeout: 60_000 });
    await expect(page.getByText(`Phone review change ${S.suffix}`, { exact: false }).first()).toBeVisible();
    await shot(page, '20-phone-review');
    await page.getByRole('button', { name: 'Approve' }).click();
    await expect(page.getByText('Approved. The IT admin can now publish it.')).toBeVisible({ timeout: 60_000 });
    await shot(page, '21-phone-review-approved');
    // The page does not scroll sideways at 390.
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
  });
});
