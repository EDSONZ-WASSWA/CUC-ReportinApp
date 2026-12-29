import fs from 'node:fs';
import path from 'node:path';
import type { APIRequestContext, Page } from '@playwright/test';

import { expect, test } from './fixtures';
import { apiToken } from './second-step';

/**
 * Phase 6 against a real API and a scratch database (no mocks). Skipped unless P6_E2E=1.
 *   P6_E2E=1 E2E_BASE_URL=http://127.0.0.1:8132 E2E_API_BASE_URL=http://127.0.0.1:8131/api/v1 \
 *     npx playwright test e2e/p6-real.spec.ts --project=desktop
 * The scratch database holds the demo seed (password demo123) and the e2e users of api/provision-e2e.php. The seed
 * sends the December church report of Kampala B and of Kireka's district: set both back to draft before the run
 * (status 'draft'; the sent times, sender and edit window empty), besides the setup written at tests 6, 7 and 8.
 * Tests run in order and share state (a draft started in one is sent in the next).
 * Output: P6_REAL_DIR (default design/p6/real, gitignored).
 */
const ENABLED = !!process.env.P6_E2E;
const API = process.env.E2E_API_BASE_URL ?? 'http://127.0.0.1:8131/api/v1';
const OUT = process.env.P6_REAL_DIR ?? path.resolve(__dirname, '../../design/p6/final');
const PASSWORD = 'demo123';

// The district pastor of Kampala A (district 2), who has a returned report and several unsent ones.
const PASTOR = 'mary.lutwama@cuc.org';
const PASTOR_DISTRICT = 2;
// The zone leader of the East Kampala Zone, who is also the pastor of Kireka.
const ZONE_LEADER = 'ekz@cuc.org';
// The station director of the South Buganda station: no district.
const STATION = 'sbs@cuc.org';
const ADMIN = 'admin@cuc.org';
// A zone leader of the South Kampala Zone with a zone posting only (no district): created on the scratch DB (see test 8).
const ZONE_ONLY = 'zl.only@cuc.org';
// The district pastor of Matugga (district 9): the demo seed gives it the most sent reports, so Home has figures.
const HOME_PASTOR = 'alice.ssemakula@cuc.org';
// The district pastor of Kampala B (district 11, eight churches): church_monthly is filled and sent by her.
const FILLER = 'harriet.nakato@cuc.org';

type Json = Record<string, any>;

const tokenFor = (request: APIRequestContext, identifier: string): Promise<string> => apiToken(request, API, identifier, PASSWORD, 'p6-real');

const auth = (token: string) => ({ Authorization: `Bearer ${token}`, Accept: 'application/json', 'Content-Type': 'application/json' });

async function get(request: APIRequestContext, token: string, p: string): Promise<Json> {
  const res = await request.get(`${API}${p}`, { headers: auth(token) });
  expect(res.status(), `GET ${p}`).toBe(200);
  return res.json();
}

async function openAs(page: Page, request: APIRequestContext, identifier: string, route: string, scheme: 'light' | 'dark' = 'light', width = 1440, height = 1000) {
  const token = await tokenFor(request, identifier);
  await page.setViewportSize({ width, height });
  await page.emulateMedia({ colorScheme: scheme });
  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  await page.evaluate((t) => window.localStorage.setItem('auth.token', t), token);
  await page.goto(route, { waitUntil: 'domcontentloaded' });
  return token;
}

const shot = (page: Page, name: string, w: number, scheme: string, full = false) =>
  page.screenshot({ path: path.join(OUT, `${name}_${w}_${scheme}.png`), fullPage: full });

/** Types into a number field: a figure shows with thousand separators until the field has the focus, so focus first, then replace. */
async function typeInto(field: import('@playwright/test').Locator, value: string) {
  await field.focus();
  await field.page().waitForTimeout(200);
  await field.fill(value);
  await field.blur();
}

/** No horizontal scroll: the page is not wider than the window (phone check). */
async function expectNoHScroll(page: Page, what: string) {
  // The page itself must not scroll sideways. A report's paper sits in its own scroll box, sized by scaling a fixed page width, so
  // it may overrun its box by a rounding pixel or two (it is 358 px in a 356 px box on a phone): allowed there, not on the page.
  const found = await page.evaluate(() => {
    const pageOver = Math.max(document.documentElement.scrollWidth - document.documentElement.clientWidth, document.body.scrollWidth - document.body.clientWidth);
    const boxes = Array.from(document.querySelectorAll('*')).filter((e) => {
      const s = getComputedStyle(e); return (s.overflowY === 'auto' || s.overflowY === 'scroll') && e.clientWidth > 0;
    });
    const box = boxes.map((e) => ({ over: e.scrollWidth - e.clientWidth, what: `${e.tagName} sw=${e.scrollWidth} cw=${e.clientWidth} ${(e.textContent ?? '').slice(0, 30)}` })).sort((a, b) => b.over - a.over)[0];
    return { pageOver, box };
  });
  expect(found.pageOver, `${what}: the page scrolls sideways by this many px`).toBeLessThanOrEqual(1);
  if (found.box) expect(found.box.over, `${what}: a scroll box overflows (${found.box.what})`).toBeLessThanOrEqual(3);
}

/** The dashboard requests a page makes, newest last, as URL objects. */
function watchDashboard(page: Page): URL[] {
  const seen: URL[] = [];
  page.on('request', (r) => {
    const u = new URL(r.url());
    if (u.pathname.endsWith('/dashboard')) seen.push(u);
  });
  return seen;
}


const state: { fillId?: number; editId?: number; signOffId?: number } = {};

const REQUIRED_COLS = ['memberships', 'ss_membership', 'tithe_ytd', 'offering_ytd', 'kireka_ytd', 'camp_offering_ytd', 'camp_expense_ytd', 'tithe_returners', 'offering_returners', 'small_groups', 'baptisms_ytd'];

// Sensible figures: returners and groups never exceed the membership (the form's own checks).
const COL_VALUES = ['500', '300', '1200000', '900000', '50000', '100000', '80000', '200', '180', '12', '4'];

/**
 * Fills the church rows of a church_monthly draft through the API (the UI work of test 3 is the first church). `warnRows` churches
 * get a Sabbath School membership above the church membership, so the form's warning cm-ss-above-members fires on that many rows
 * (L196: one tick and one note for the id). The declaration is ticked.
 */
async function fillChurchRows(request: APIRequestContext, token: string, id: number, warnRows: number): Promise<Json> {
  const cur = (await get(request, token, `/submissions/${id}`)).submission;
  const answers: Json = JSON.parse(JSON.stringify(cur.answers));
  const changed: string[] = [];
  let warn = 0;
  for (const row of cur.church_rows as Json[]) {
    if (row.status === 'filled') continue;
    REQUIRED_COLS.forEach((c, i) => {
      answers.stats[`church_${row.church_id}`][c] = c === 'ss_membership' && warn < warnRows ? '600' : COL_VALUES[i];
      changed.push(`stats.church_${row.church_id}.${c}`);
    });
    warn += 1;
  }
  answers.decl = { declaration: true };
  changed.push('decl.declaration');
  const put = await request.put(`${API}/submissions/${id}`, { headers: auth(token), data: { answers, changed_paths: changed, base_version: cur.answers_version } });
  expect(put.status(), await put.text()).toBe(200);
  return (await put.json()).submission;
}

/** A church_monthly draft of the open month with every church filled and two warnings (the pastor ekz: nothing sent yet). */
async function readyChurchDraft(request: APIRequestContext, who: string): Promise<number> {
  const token = await tokenFor(request, who);
  const items = (await get(request, token, '/my/forms')).data as Json[];
  const item = items.find((i) => i.form.key === 'church_monthly' && i.period.label === 'December 2026')!;
  expect(item, `${who} has a December church_monthly item`).toBeTruthy();
  let id = item.submission_id as number | null;
  if (!id) {
    const res = await request.post(`${API}/forms/church_monthly/periods/${item.period.id}/draft`, { headers: auth(token), data: {} });
    expect([200, 201], await res.text()).toContain(res.status());
    id = (await res.json()).submission.id as number;
  }
  const sub = (await get(request, token, `/submissions/${id}`)).submission;
  if (sub.status === 'draft' && (sub.church_rows as Json[]).some((r) => r.status !== 'filled')) await fillChurchRows(request, token, id, 2);
  return id;
}

const tone = {
  sent: 'rgb(14, 111, 100)', // theme.report.pillGood.fg (light)
  soon: 'rgb(154, 91, 0)', // pillWarn.fg: not sent, more than 7 days left
  urgent: 'rgb(193, 51, 63)', // pillBad.fg: not sent, 7 days or fewer, or overdue
};

async function colourOf(page: Page, text: string | RegExp) {
  return page.getByText(text).first().evaluate((el) => getComputedStyle(el).color);
}

/** Opens a My Forms card by its department name when a text that sits inside it is not on screen yet (a card may open by itself). */
async function openCard(page: Page, name: string, inside: string | RegExp) {
  const card = page.getByRole('button', { name: new RegExp(`^${name}: `) }).first();
  await expect(card).toBeVisible({ timeout: 90_000 });
  if (!(await page.getByText(inside).first().isVisible().catch(() => false))) await card.click();
  await expect(page.getByText(inside).first()).toBeVisible();
}

/** The row button (Start report, Continue or View) of a form row found by its text. */
function rowButton(page: Page, title: RegExp) {
  return page.getByText(title).last().locator('xpath=ancestor::*[.//*[@role="button"]][1]').getByRole('button').first();
}

const nextSave = (page: Page) =>
  page.waitForResponse((r) => r.request().method() === 'PUT' && /\/submissions\/\d+$/.test(new URL(r.url()).pathname), { timeout: 60_000 });

test.describe('p6 real API', () => {
  test.skip(!ENABLED, 'set P6_E2E=1');
  test.setTimeout(600_000);

  test.beforeAll(() => fs.mkdirSync(OUT, { recursive: true }));

  test('2. My Forms: due report, days left and colour, earlier unsent report, department cards, send opens', async ({ page, request }) => {
    // No setup: the list carries every earlier period of the last twelve months with no sent report (L196), draft or not.
    const token = await tokenFor(request, PASTOR);
    const list = (await get(request, token, '/my/forms')).data as Json[];
    const unsentEarlier = list.filter((i) => i.days_left < 0 && !i.submission_id);
    expect(unsentEarlier.length, 'earlier periods with no draft at all are listed').toBeGreaterThan(5);
    expect(new Set(unsentEarlier.map((i) => i.period.label)).size, 'several earlier periods, not one').toBeGreaterThan(2);
    for (const i of list) expect(i.display_status === 'submitted' || i.days_left !== undefined).toBe(true);
    const dueDec = list.find((i) => i.form.key === 'district_monthly' && i.period.label === 'December 2026')!;
    const earlier = list.find((i) => i.form.key === 'district_monthly' && i.period.label === 'November 2026')!;
    expect(earlier, 'the default list carries the earlier unsent report').toBeTruthy();
    expect(earlier.days_left).toBeLessThan(0);
    // How many days are left depends on the day of the run; the colour below follows the count.
    expect(dueDec.days_left).toBeGreaterThanOrEqual(0);

    await openAs(page, request, PASTOR, '/forms');
    await expect(page.getByText('NEXT TO FINISH', { exact: false }).first()).toBeVisible({ timeout: 120_000 });
    // filters at every width, with the quarter-end dot on Quarterly
    for (const name of [/^Monthly/, /^Quarterly/, /^Bi-annual/]) await expect(page.getByRole('tab', { name })).toBeVisible();
    await page.getByRole('tab', { name: /^Monthly/ }).click();
    // department cards with a count of forms still to send
    await expect(page.getByRole('button', { name: /^Officers: \d+ to send/ })).toBeVisible();
    await expect(page.getByRole('button', { name: /^Stewardship\/Development\/PGD: \d+ to send/ })).toBeVisible();
    await openCard(page, 'Officers', 'November 2026');
    // the due report: days left from the server, orange while more than 7 days are left
    const dueText = `${dueDec.days_left} days left`;
    await expect(page.getByText(dueText, { exact: true }).first()).toBeVisible();
    expect(await colourOf(page, dueText)).toBe(dueDec.days_left > 7 ? tone.soon : tone.urgent);
    // the earlier unsent report: overdue and red
    const overdue = `${Math.abs(earlier.days_left)} days overdue`;
    await expect(page.getByText(overdue, { exact: true }).first()).toBeVisible();
    expect(await colourOf(page, overdue)).toBe(tone.urgent);
    await expect(page.getByText('November 2026', { exact: false }).first()).toBeVisible();
    // and the month before it, still inside the twelve months, also red
    const octItem = list.find((i) => i.form.key === 'district_monthly' && i.period.label === 'October 2026')!;
    expect(octItem, 'October is listed too').toBeTruthy();
    const octText = `${Math.abs(octItem.days_left)} days overdue`;
    await expect(page.getByText(octText, { exact: true }).first()).toBeVisible();
    expect(await colourOf(page, octText)).toBe(tone.urgent);
    await shot(page, '02-my-forms-monthly', 1440, 'light', true);

    // Bi-annual: the report that cannot be sent yet says when it can
    await page.getByRole('tab', { name: /^Bi-annual/ }).click();
    await openCard(page, 'Stewardship/Development/PGD', /Church Development Department/);
    const dev = list.find((i) => i.form.key === 'development_h')!;
    expect(dev.send_open).toBe(false);
    await expect(page.getByText(/^Can be sent from /).first()).toBeVisible();
    await shot(page, '02-my-forms-biannual', 1440, 'light', true);
  });


  test('3. fill church_monthly church by church, then Preview & submit and send', async ({ page, request }) => {
    test.setTimeout(900_000);
    const token = await openAs(page, request, FILLER, '/forms');
    // the church report is monthly: its December row
    await page.getByRole('tab', { name: /^Monthly/ }).click({ timeout: 120_000 });
    await openCard(page, 'Officers', /^MONTHLY REPORT TO THE OFFICE[^\n]*· December 2026$/);
    await rowButton(page, /^MONTHLY REPORT TO THE OFFICE[^\n]*· December 2026$/).click();
    await page.waitForURL(/\/forms\/\d+$/, { timeout: 60_000 });
    state.fillId = Number(page.url().split('/').pop());
    console.log('FILL ID', state.fillId, page.url());

    // a re-run starts from an empty draft: clear whatever an earlier run saved
    const before = (await get(request, token, `/submissions/${state.fillId}`)).submission;
    if ((before.church_rows as Json[]).some((r) => r.status !== 'not_started')) {
      const blank: Json = JSON.parse(JSON.stringify(before.answers));
      const paths: string[] = [];
      for (const row of before.church_rows as Json[]) {
        for (const c of REQUIRED_COLS) { blank.stats[`church_${row.church_id}`][c] = null; paths.push(`stats.church_${row.church_id}.${c}`); }
      }
      const res = await request.put(`${API}/submissions/${state.fillId}`, { headers: auth(token), data: { answers: blank, changed_paths: paths, base_version: before.answers_version } });
      expect(res.status(), await res.text()).toBe(200);
      await page.reload({ waitUntil: 'domcontentloaded' });
    }

    const statusOf = async (name: string) => ((await get(request, token, `/submissions/${state.fillId}`)).submission.church_rows as Json[]).find((r) => r.name === name)?.status;
    await page.getByRole('radio', { name: 'Church by church' }).click({ timeout: 120_000 });
    await expect(page.getByText('0 of 8 churches filled')).toBeVisible({ timeout: 60_000 });
    await expect(page.getByRole('button', { name: 'BUKOTO: Not started' })).toBeVisible();
    expect(await statusOf('BUKOTO')).toBe('not_started');
    await shot(page, '03-fill-church-list', 1440, 'light', true);

    // one required cell: started
    await page.getByRole('button', { name: /^BUKOTO/ }).click();
    const inputs = page.locator('input:not([aria-label="Search"])');
    await expect(inputs.first()).toBeVisible();
    const saved1 = nextSave(page);
    await inputs.nth(0).fill(COL_VALUES[0]);
    await inputs.nth(0).blur();
    await saved1;
    await page.getByRole('button', { name: /All churches/ }).click();
    await expect(page.getByRole('button', { name: 'BUKOTO: Started' })).toBeVisible();
    expect(await statusOf('BUKOTO'), 'server says started').toBe('in_progress');

    // every required cell (11): filled
    await page.getByRole('button', { name: /^BUKOTO/ }).click();
    for (let i = 1; i < 11; i += 1) {
      const saved = nextSave(page);
      await inputs.nth(i).fill(COL_VALUES[i]);
      await inputs.nth(i).blur();
      await saved;
    }
    await page.getByRole('button', { name: /All churches/ }).click();
    await expect(page.getByRole('button', { name: 'BUKOTO: Filled' })).toBeVisible();
    expect(await statusOf('BUKOTO'), 'server says filled').toBe('filled');
    await expect(page.getByText('1 of 8 churches filled')).toBeVisible();

    // the same after a reload (the server's church_rows)
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.getByRole('radio', { name: 'Church by church' }).click({ timeout: 90_000 });
    await expect(page.getByRole('button', { name: 'BUKOTO: Filled' })).toBeVisible({ timeout: 60_000 });
    await expect(page.getByRole('button', { name: 'KABULENGWA: Not started' })).toBeVisible();
    await shot(page, '03-fill-church-list-after', 1440, 'light', true);

    // the other seven churches and the declaration: through the API (the UI work above is what the test proves)
    // Two of them get a Sabbath School membership above the church membership: the same warning fires on two church rows.
    const after = await fillChurchRows(request, token, state.fillId!, 2);
    expect((after.church_rows as Json[]).every((r) => r.status === 'filled')).toBe(true);
    // Preview & submit opens on the paper
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.getByRole('button', { name: 'Preview & submit' }).click({ timeout: 90_000 });
    await page.waitForURL(/\/preview/, { timeout: 60_000 });
    await expect(page.getByText('Preview and submit').first()).toBeVisible({ timeout: 60_000 });
    await page.waitForTimeout(4000);
    await shot(page, '03-preview-submit', 1440, 'light', true);
    // the paper first, with the sender line, and no error
    await expect(page.getByText('CENTRAL UGANDA CONFERENCE').first()).toBeVisible({ timeout: 60_000 });
    await expect(page.getByText('Errors — must fix before submitting')).toHaveCount(0);
    // the warning fires on two churches: one block, one tick, one note, the churches named (L196)
    const ticks = page.getByRole('checkbox', { name: 'I have checked this' });
    await expect(ticks, 'one tick for a warning that fires on two churches').toHaveCount(1);
    await expect(page.getByText('Sabbath school membership exceeds church membership.')).toHaveCount(1);
    await expect(page.getByText(/Sabbath school membership exceeds church membership\.[^\n]*\([A-Z][^)]*, [A-Z][^)]*\)/).first()).toBeVisible();
    await ticks.click();
    await expect(page.getByPlaceholder('Optional note'), 'one note for the one warning').toHaveCount(1);
    await page.getByPlaceholder('Optional note').fill('Two churches count their members in the Sabbath School.');
    await shot(page, '03-preview-warnings', 1440, 'light', true);
    // send: the checks pass, the report goes
    await page.getByRole('checkbox', { name: 'I confirm these figures are correct.' }).click();
    const sent = page.waitForResponse((r) => r.request().method() === 'POST' && /\/submissions\/\d+\/submit$/.test(new URL(r.url()).pathname), { timeout: 120_000 });
    await page.getByRole('button', { name: 'Submit report' }).click();
    const sentRes = await sent;
    expect(sentRes.status(), await sentRes.text()).toBe(200);
    // the body carries the plain warning id and one note keyed by it: no row in any key
    const body = JSON.parse(sentRes.request().postData() ?? '{}') as Json;
    expect(body.acknowledged_warnings).toEqual(['cm-ss-above-members']);
    expect(Object.keys(body.warning_notes ?? {})).toEqual(['cm-ss-above-members']);
    await expect(page.getByText('Reference number')).toBeVisible({ timeout: 60_000 });
    await shot(page, '03-submitted', 1440, 'light');
    const final = (await get(request, token, `/submissions/${state.fillId}`)).submission;
    expect(final.status).toBe('submitted');
    expect(final.sent?.by?.name).toBe('Pr. Harriet Nakato');
    expect((final.church_rows as Json[]).every((r) => r.status === 'filled')).toBe(true);
  });


  test('4. Reports: month strip against meta.months, drafts left out, returned report, latest sender', async ({ page, request }) => {
    // Setup (scratch DB, through the API): the December church report was returned by the Executive Secretary and is
    // sent again by the district's associate, so its latest sender is not its first.
    const mary = await tokenFor(request, PASTOR);
    const reqs: URL[] = [];
    page.on('request', (r) => { const u = new URL(r.url()); if (u.pathname.endsWith('/submissions') && r.method() === 'GET') reqs.push(u); });
    await openAs(page, request, PASTOR, '/reports');
    const api = await get(request, mary, '/submissions?year=2026&status=submitted,returned');
    const months = api.meta.months as Record<string, number>;
    await expect(page.getByRole('tab', { name: /^December 2026/ })).toBeVisible({ timeout: 120_000 });

    // the strip counts are the server's `meta.months`
    const stripCounts = async () => {
      const names = await page.getByRole('tab', { name: /^[A-Za-z]+ 2026(, \d+ reports?)?$/ }).evaluateAll((els) => els.map((e) => e.getAttribute('aria-label') ?? e.textContent ?? ''));
      return names.map((n) => Number(/, (\d+) report/.exec(n)?.[1] ?? 0));
    };
    await expect.poll(stripCounts, { timeout: 90_000 }).toEqual(Array.from({ length: 12 }, (_, i) => months[String(i + 1)] ?? 0));
    const total = Object.values(months).reduce((a, b) => a + b, 0);
    expect(total).toBeGreaterThan(0);

    // December is the current month: its reports, grouped by department, with who sent them
    const dec = await get(request, mary, '/submissions?year=2026&status=submitted,returned&month=2026-12');
    await expect(page.getByText('Fix and resend')).toHaveCount((dec.data as Json[]).filter((r) => r.status === 'returned').length, { timeout: 60_000 });
    for (const r of dec.data as Json[]) await expect(page.getByText(r.reference_no, { exact: false }).first()).toBeVisible();
    const resent = (dec.data as Json[]).find((r) => r.id === 2) ?? (dec.data as Json[]).find((r) => r.form_key === 'church_monthly')!;
    expect(resent.sent.by.name).toBe('Pr. David Kigozi');
    await expect(page.getByText(`Sent by ${resent.sent.by.name} on`, { exact: false })).toBeVisible();
    await expect(page.getByText('Draft', { exact: true })).toHaveCount(0);
    await shot(page, '04-reports-december', 1440, 'light', true);
    const listCall = reqs.find((u) => u.searchParams.get('month') === '2026-12');
    expect(listCall?.searchParams.get('status'), 'the list asks for sent and returned reports only').toBe('submitted,returned');

    // a month with no report (a draft sits in November; drafts are not listed)
    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const emptyNo = Number(Object.keys(months).find((m) => (months[m] ?? 0) === 0) ?? 1);
    const emptyName = MONTHS[emptyNo - 1];
    const drafts = await get(request, mary, `/submissions?year=2026&status=draft&month=2026-${String(emptyNo).padStart(2, '0')}`);
    console.log(`drafts the API holds for ${emptyName} (not shown):`, (drafts.data as Json[]).length);
    await page.getByRole('tab', { name: new RegExp(`^${emptyName} 2026`) }).click();
    await expect(page.getByText(`No report has been submitted for ${emptyName} 2026 yet.`)).toBeVisible();
    await expect(page.getByText('Draft', { exact: true })).toHaveCount(0);
    await shot(page, '04-reports-empty-month', 1440, 'light');

    // an earlier month lists its report
    const sepKey = Object.entries(months).find(([m, n]) => n > 0 && m !== '12')?.[0];
    if (sepKey) {
      await page.getByRole('tab', { name: new RegExp(`^${['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'][Number(sepKey) - 1]} 2026`) }).click();
      await expect(page.getByText(/^CUC-2026-/).first()).toBeVisible();
    }

    // "Fix and resend" opens the normal fill screen, not the edit mode. The seeded returned report of Matugga (Alice, land_q Q4) is the one.
    const returned = (await get(request, await tokenFor(request, HOME_PASTOR), '/submissions?year=2026&status=returned&month=2026-12')).data as Json[];
    expect(returned.length, 'Matugga has a returned report in December').toBeGreaterThan(0);
    await openAs(page, request, HOME_PASTOR, '/reports');
    await page.getByRole('tab', { name: /^December 2026/ }).click({ timeout: 120_000 });
    await expect(page.getByText('Returned for correction').first()).toBeVisible({ timeout: 90_000 });
    await shot(page, '04-reports-returned', 1440, 'light', true);
    await page.getByRole('button', { name: 'Fix and resend' }).first().click();
    await page.waitForURL(/\/forms\/\d+$/, { timeout: 60_000 });
    expect(page.url()).not.toContain('edit=1');
    await expect(page.getByText('You are editing a sent report')).toHaveCount(0);

    // the full report names the first sender as well
    await openAs(page, request, PASTOR, `/reports/${resent.id}`);
    await expect(page.getByText(/First sent by Pr\. Mary Lutwama/).first()).toBeVisible({ timeout: 90_000 });
    await expect(page.getByText(/Sent by Pr\. David Kigozi/).first()).toBeVisible();
  });


  test('5. edit inside the window: churches named, derived totals, a warning on two churches, the edit conflict re-check, History field changes', async ({ page, request }) => {
    const mary = await tokenFor(request, PASTOR);
    const david = await tokenFor(request, 'david.kigozi@cuc.org');
    const reports = await get(request, mary, '/submissions?year=2026&status=submitted&month=2026-12');
    const target = (reports.data as Json[]).find((r) => r.id === 2 && r.can?.edit) ?? (reports.data as Json[]).find((r) => r.form_key === 'church_monthly' && r.can?.edit);
    expect(target, 'the December church report is inside its edit window').toBeTruthy();
    state.editId = target!.id;
    const full = (await get(request, mary, `/submissions/${state.editId}`)).submission;
    const keys = Object.keys(full.answers.stats as Json).filter((k) => k.startsWith('church_'));
    const [k1, k2, k3] = keys;
    const rows = full.answers.stats as Json;
    const names = [rows[k1]._church_name as string, rows[k2]._church_name as string];
    const oldSs = [rows[k1].ss_membership, rows[k2].ss_membership];
    const changesBefore = Number((await get(request, mary, `/submissions/${state.editId}/changes`)).data.length);

    await openAs(page, request, PASTOR, '/reports');
    await page.getByRole('tab', { name: /^December 2026/ }).click({ timeout: 120_000 });
    await expect(page.getByText(/Edit window: .* left/).first()).toBeVisible({ timeout: 90_000 });
    await page.getByText(target!.reference_no, { exact: false }).first().locator('xpath=ancestor::*[.//*[@role="button"][normalize-space()="Edit"]][1]').getByRole('button', { name: 'Edit' }).click();
    await page.waitForURL(/\/forms\/\d+\?edit=1/, { timeout: 60_000 });
    await expect(page.getByText('You are editing a sent report')).toBeVisible({ timeout: 90_000 });
    // a sent report carries no "days left"
    await expect(page.getByText(/days left$/)).toHaveCount(0);

    // a Sabbath School membership above the church membership in two churches: the form's own warning fires on two rows
    const NEWV = String(80000 + (Date.now() % 9000));
    const dryBodies: Json[] = [];
    page.on('request', (r) => { if (r.method() === 'POST' && /\/submissions\/\d+\/edits$/.test(new URL(r.url()).pathname)) dryBodies.push(JSON.parse(r.postData() ?? '{}')); });
    const ssFields = page.getByLabel('Total sabbath school membership');
    for (const i of [0, 1]) {
      await typeInto(ssFields.nth(i), NEWV);
    }
    await page.getByRole('button', { name: 'Review changes' }).first().click();
    const sheet = page.getByRole('dialog');
    await expect(sheet.getByText('Check your changes')).toBeVisible({ timeout: 60_000 });
    // each change names its church, old to new
    for (const n of names) await expect(sheet.getByText(`${n} · Total sabbath school membership`)).toBeVisible();
    await expect(sheet.getByText(`${oldSs[0]} → ${NEWV}`, { exact: true }).first()).toBeVisible();
    console.log('FIRST dry-run changed_paths:', JSON.stringify(dryBodies.map((b) => b.changed_paths)));
    // the totals the server works out are listed apart, as totals
    await expect(sheet.getByText('Worked out from your changes')).toBeVisible();
    await expect(sheet.getByText(/\(total\)$/).first()).toBeVisible();
    // one warning block for two churches: both named, one tick, one note
    const warn = sheet.getByText(/Sabbath school membership exceeds church membership\./);
    await expect(warn).toHaveCount(1);
    for (const n of names) await expect(warn).toContainText(n);
    const ticks = sheet.getByRole('checkbox', { name: 'I have checked this' });
    await expect(ticks, 'one block for the warning, however many rows it fires on').toHaveCount(1);
    await expect(sheet.getByRole('button', { name: 'Save changes' })).toBeDisabled();
    await shot(page, '05-edit-sheet', 1440, 'light');
    // the dry run saved nothing
    expect(Number((await get(request, mary, `/submissions/${state.editId}/changes`)).data.length), 'the dry run writes no change').toBe(changesBefore);
    await ticks.first().click();
    await sheet.getByPlaceholder('Optional note').first().fill('Checked with the church treasurer.');

    // a second session: the associate saves an edit while this sheet is open
    const cur = (await get(request, david, `/submissions/${state.editId}`)).submission;
    const theirs: Json = JSON.parse(JSON.stringify(cur.answers));
    theirs.stats[k3].tithe_ytd = Number(theirs.stats[k3].tithe_ytd) + 1;
    const theirPaths = [`stats.${k3}.tithe_ytd`];
    const dry = await request.post(`${API}/submissions/${state.editId}/edits`, { headers: auth(david), data: { answers: theirs, changed_paths: theirPaths, base_version: cur.answers_version, dry_run: true } });
    expect(dry.status(), await dry.text()).toBe(200);
    const ids = [...new Set(((await dry.json()).warnings as Json[]).map((w) => w.id as string))];
    const theirSave = await request.post(`${API}/submissions/${state.editId}/edits`, { headers: auth(david), data: { answers: theirs, changed_paths: theirPaths, base_version: cur.answers_version, acknowledged_warnings: ids } });
    expect(theirSave.status(), await theirSave.text()).toBe(200);

    // Save on the stale sheet: told so, shown the new figures, ticks cleared; nothing was saved on stale figures
    const stale = page.waitForResponse((r) => r.request().method() === 'POST' && /\/submissions\/\d+\/edits$/.test(new URL(r.url()).pathname) && !String(r.request().postData()).includes('dry_run'), { timeout: 60_000 });
    const rerun = page.waitForResponse((r) => r.request().method() === 'POST' && /\/submissions\/\d+\/edits$/.test(new URL(r.url()).pathname) && String(r.request().postData()).includes('dry_run') && r.status() === 200, { timeout: 60_000 });
    await sheet.getByRole('button', { name: 'Save changes' }).click();
    expect((await stale).status(), 'the server refuses an edit made on an old version').toBe(409);
    await rerun; // the sheet checks the changes again on the new version
    await page.waitForTimeout(1000);
    await expect(page.getByText(/Pr\. David Kigozi changed this report while you were editing|changed this report while you were editing/).first()).toBeVisible({ timeout: 60_000 });
    await expect(sheet.getByText('Check your changes')).toBeVisible({ timeout: 60_000 });
    await shot(page, '05-edit-conflict', 1440, 'light');
    console.log('dry-run bodies changed_paths:', JSON.stringify(dryBodies.map((b) => ({ dry: !!b.dry_run, paths: b.changed_paths }))));
    expect((await get(request, mary, `/submissions/${state.editId}`)).submission.answers.stats[k1].ss_membership, 'nothing saved on the old version').toBe(rows[k1].ss_membership);

    // tick again and save
    await sheet.getByRole('checkbox', { name: 'I have checked this' }).first().click();
    await sheet.getByPlaceholder('Optional note').first().fill('Checked with the church treasurer.');
    const saved = page.waitForResponse((r) => r.request().method() === 'POST' && /\/submissions\/\d+\/edits$/.test(new URL(r.url()).pathname) && !String(r.request().postData()).includes('dry_run'), { timeout: 60_000 });
    await sheet.getByRole('button', { name: 'Save changes' }).click();
    const res = await saved;
    expect(res.status(), await res.text()).toBe(200);
    const sentBody = JSON.parse(res.request().postData() ?? '{}') as Json;
    expect(sentBody.acknowledged_warnings, 'plain ids').toContain('cm-ss-above-members');
    expect(Object.keys(sentBody.warning_notes ?? {}).every((k) => !/[:.]/.test(k)), 'no row in a note key').toBe(true);

    // the server kept both edits: this one and the other session's
    const after = (await get(request, mary, `/submissions/${state.editId}`)).submission;
    expect(after.status).toBe('submitted');
    expect(Number(after.answers.stats[k1].ss_membership)).toBe(Number(NEWV));
    expect(Number(after.answers.stats[k2].ss_membership)).toBe(Number(NEWV));
    expect(Number(after.answers.stats[k3].tithe_ytd), 'the other session kept').toBe(Number(rows[k3].tithe_ytd) + 1);
    const changes = (await get(request, mary, `/submissions/${state.editId}/changes`)).data as Json[];
    const ch = changes.find((c) => c.field_path === `stats.${k1}.ss_membership` && Number(c.new_value) === Number(NEWV));
    expect(ch, 'a change row for the cell').toBeTruthy();
    expect(Number(ch!.old_value)).toBe(Number(oldSs[0]));
    expect(Number(ch!.new_value)).toBe(Number(NEWV));

    // the report's history opens an edit to its field changes
    await page.goto(`/reports/${state.editId}`, { waitUntil: 'domcontentloaded' });
    await expect(page.getByText('History', { exact: true })).toBeVisible({ timeout: 90_000 });
    const editRows = page.getByRole('button', { name: /^edit\b/ });
    await expect(editRows.first()).toBeVisible({ timeout: 60_000 });
    await expect(page.getByText(`${names[0]} · Total sabbath school membership`)).toHaveCount(0);
    for (let i = 0; i < await editRows.count(); i += 1) await editRows.nth(i).click();
    await expect(page.getByText(`${names[0]} · Total sabbath school membership`).first()).toBeVisible({ timeout: 60_000 });
    await expect(page.getByText(`${names[1]} · Total sabbath school membership`).first()).toBeVisible();
    await shot(page, '05-history-after-edit', 1440, 'light', true);
  });


  test('6. after the window: Ask to edit, the IT admin grants it, the pastor sees Edit with time left', async ({ page, request }) => {
    // Setup on the scratch DB by hand (the window is closed by moving its end into the past):
    //   UPDATE submissions SET edit_window_ends_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR WHERE id = 138;
    const mary = await tokenFor(request, PASTOR);
    const stats = (await get(request, mary, '/submissions?year=2026&status=submitted&month=2026-12')).data.find((r: Json) => r.form_key === 'secretary_stats_q') as Json;
    expect(stats, 'the Q4 statistics report').toBeTruthy();
    expect(stats.can.request_edit, 'the window of the Q4 statistics report is closed').toBe(true);
    expect(stats.can.edit).toBe(false);

    await openAs(page, request, PASTOR, '/reports');
    await page.getByRole('tab', { name: /^December 2026/ }).click({ timeout: 120_000 });
    const row = page.getByText(stats.reference_no, { exact: false }).first().locator('xpath=ancestor::*[.//*[@role="button"][normalize-space()="Ask to edit"]][1]');
    await expect(row.getByText('Read only')).toBeVisible({ timeout: 90_000 });
    await row.getByRole('button', { name: 'Ask to edit' }).click();
    const dlg = page.getByRole('dialog');
    await expect(dlg.getByText('Ask to edit this report')).toBeVisible();
    await shot(page, '06-ask-to-edit', 1440, 'light');
    await dlg.getByPlaceholder('Why does it need to change?').fill('A church reported a late baptism that must be added.');
    await dlg.getByRole('button', { name: 'Send request' }).click();
    await expect(page.getByText(/^Edit asked on /).first()).toBeVisible({ timeout: 60_000 });
    const pending = (await get(request, mary, `/submissions/${stats.id}`)).submission;
    expect(pending.edit_request?.status).toBe('pending');
    expect(pending.can.edit).toBe(false);

    // the IT admin grants it (API: the admin screens are outside phase 6)
    const admin = await tokenFor(request, ADMIN);
    const list = (await get(request, admin, '/admin/edit-requests?status=pending')).data as Json[];
    const mine = list.find((r) => r.reason?.includes('late baptism'));
    expect(mine, 'the request reaches the IT admin').toBeTruthy();
    const grant = await request.post(`${API}/admin/edit-requests/${mine!.id}/grant`, { headers: auth(admin), data: { hours: 24 } });
    expect(grant.status(), await grant.text()).toBe(200);

    // the pastor now sees Edit with the time left
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.getByRole('tab', { name: /^December 2026/ }).click({ timeout: 120_000 });
    await expect(page.getByText(/Edit window: .* left/).first()).toBeVisible({ timeout: 90_000 });
    const after = (await get(request, mary, `/submissions/${stats.id}`)).submission;
    expect(after.can.edit).toBe(true);
    expect(after.edit_request?.status).toBe('granted');
    const row2 = page.getByText(stats.reference_no, { exact: false }).first().locator('xpath=ancestor::*[.//*[@role="button"][normalize-space()="Edit"]][1]');
    await expect(row2.getByRole('button', { name: 'Edit' })).toBeVisible();
    // about 23 or 24 hours: "1 d 0 h" or "23 h ..."
    await expect(row2.getByText(/Edit window: (1 d 0 h|23 h \d+ min) left/)).toBeVisible();
    await shot(page, '06-edit-granted', 1440, 'light', true);
  });


  test('1. pastor Home: KPI ranges, trend, donut, extra cards, a past period', async ({ page, request }) => {
    const seen = watchDashboard(page);
    const responses: Json[] = [];
    page.on('response', async (r) => {
      if (new URL(r.url()).pathname.endsWith('/dashboard') && r.status() === 200) responses.push(await r.json().catch(() => ({})));
    });
    await openAs(page, request, HOME_PASTOR, '/dashboard');
    await expect(page.getByText('Membership growth')).toBeVisible({ timeout: 180_000 });
    const pick = async (menu: RegExp, option: string) => {
      await page.getByRole('button', { name: menu }).first().click();
      await page.getByRole('dialog').getByRole('button', { name: option, exact: true }).click();
    };
    const lastReq = () => seen[seen.length - 1];
    expect(seen[0].searchParams.get('month'), 'the default view sends no month').toBeNull();

    // the baptisms card: its own range, its own figure
    const card = page.getByRole('button', { name: /^Baptisms: Range/ }).locator('xpath=ancestor::*[.//*[normalize-space(text())="Baptisms"]][1]');
    const kpiOf = (key: string) => (responses[responses.length - 1]?.kpis as Json[] | undefined)?.find((k) => k.key === key);
    const settled = async (key: string, range: string) => {
      await expect.poll(() => kpiOf(key)?.range, { timeout: 60_000 }).toBe(range);
      return kpiOf(key)!;
    };
    const ytd = await settled('baptisms', 'ytd');
    await expect(card).toContainText(Number(ytd.value).toLocaleString('en-US'));
    await pick(/^Baptisms: Range/, 'This month');
    await expect.poll(() => lastReq().searchParams.get('range_baptisms')).toBe('month');
    expect(lastReq().searchParams.get('month'), 'a month range names its month').toMatch(/^\d{4}-\d{2}$/);
    const month = await settled('baptisms', 'month');
    await expect(card).toContainText(Number(month.value).toLocaleString('en-US'));
    expect(month.value, 'the month figure differs from the year so far').not.toBe(ytd.value);
    expect(month.from).toMatch(/-01$/);
    await expect(page.getByText('Quarterly figure').first()).toBeVisible();
    await pick(/^Baptisms: Range/, 'This quarter');
    await expect.poll(() => lastReq().searchParams.get('range_baptisms')).toBe('quarter');
    const quarter = await settled('baptisms', 'quarter');
    await expect(card).toContainText(Number(quarter.value).toLocaleString('en-US'));
    console.log('baptisms: year so far', ytd.value, 'month', month.value, 'quarter', quarter.value);
    // the membership card moves on its own too
    await pick(/Membership: Range/i, 'This month');
    await expect.poll(() => lastReq().searchParams.get('range_membership')).toBe('month');
    await settled('membership', 'month');
    await expect(page.getByText(/^1 Dec to 31 Dec 2026$/).first()).toBeVisible({ timeout: 60_000 });
    await shot(page, '01-home-month-ranges', 1440, 'light', true);

    // the trend: 4 quarters by default, 8 on request
    await expect(page.getByText(/Q\d '2\d/)).toHaveCount(4, { timeout: 30_000 });
    await pick(/^Chart range/, 'Last 8 quarters');
    await expect.poll(() => lastReq().searchParams.get('trend_range')).toBe('8q');
    // the scratch data starts in 2026, so the server has four quarters to give even for eight; the chart draws what it gets
    await expect.poll(() => (responses[responses.length - 1]?.trend as Json[] | undefined)?.length).toBeGreaterThan(0);
    await expect(page.getByText(/Q\d '2\d/)).toHaveCount((responses[responses.length - 1].trend as Json[]).length, { timeout: 60_000 });

    // the donut: a range menu and a chip per department
    await pick(/^Submission status: Year so far/, 'This quarter');
    await expect.poll(() => lastReq().searchParams.get('range')).toBe('quarter');
    const chip = page.getByText(/^Stewardship\/Development\/PGD · \d+\/\d+$/).first();
    await expect(chip).toBeVisible();
    const [done, due] = (await chip.innerText()).match(/(\d+)\/(\d+)$/)!.slice(1).map(Number);
    await chip.click();
    await expect(page.getByText(`${done}/${due}`, { exact: true }).first()).toBeVisible();
    await expect(page.getByText('All departments', { exact: true })).toBeVisible();

    // the extra cards
    for (const t of ['Membership growth', 'Tithe per member, by church', 'Tithe sent on and target']) await expect(page.getByText(t).first()).toBeVisible();
    await shot(page, '01-home-after-menus', 1440, 'light', true);

    // a past period anchors every card: the request names the period and carries no month
    const before = seen.length;
    await page.getByRole('button', { name: 'Select period' }).click();
    await expect(page.getByRole('dialog').getByText('Q3 2026', { exact: true })).toBeVisible();
    await page.getByRole('dialog').getByText('Q3 2026', { exact: true }).click();
    await expect.poll(() => seen.length, { timeout: 60_000 }).toBeGreaterThan(before);
    const past = seen.slice(before).find((u) => u.searchParams.get('period')) ?? lastReq();
    expect(past.searchParams.get('period'), 'the past period is sent').toBeTruthy();
    expect(past.searchParams.get('month'), 'a past period sends no month').toBeNull();
  });


  test('7. sign-off: the pastor sees the waiting list, opens one and confirms', async ({ page, request }) => {
    // Setup on the scratch DB by hand (no seeded form is a treasury form yet; phase 11 brings them): youth_m requires sign-off, and
    // two of Matugga's sent youth_m reports are churches' (97 BUWAMBO, 108 GALAMBA):
    //   UPDATE forms SET requires_sign_off = 1 WHERE `key` = 'youth_m';
    //   UPDATE submissions SET subject_type = 'church', church_id = 203, subject_key = 'church:203' WHERE id = 97; (and 108 with church 208)
    const alice = await tokenFor(request, HOME_PASTOR);
    const pending = (await get(request, alice, '/sign-offs/pending')).data as Json[];
    expect(pending.length, 'two reports wait').toBe(2);
    const target = pending.find((r) => r.church === 'BUWAMBO')!;
    state.signOffId = target.id;

    await openAs(page, request, HOME_PASTOR, '/dashboard');
    // the menu entry shows while the list is not empty
    await expect(page.getByRole('link', { name: 'Waiting for you' })).toBeVisible({ timeout: 120_000 });
    await page.getByRole('link', { name: 'Waiting for you' }).click();
    await expect(page.getByText('Waiting for your confirmation').first()).toBeVisible({ timeout: 60_000 });
    for (const r of pending) await expect(page.getByText(r.church, { exact: false }).first()).toBeVisible();
    await expect(page.getByText(/Sent by Pr\. Alice Ssemakula on/).first()).toBeVisible();
    await shot(page, '07-sign-off-list', 1440, 'light', true);

    // open one: the paper, and Confirm
    await page.getByText('BUWAMBO', { exact: false }).first().locator('xpath=ancestor::*[.//*[@role="button"][normalize-space()="Open the report"]][1]').getByRole('button', { name: 'Open the report' }).click();
    await page.waitForURL(new RegExp(`/reports/${target.id}$`), { timeout: 60_000 });
    await expect(page.getByText('Confirm this report')).toBeVisible({ timeout: 90_000 });
    await expect(page.getByText('CENTRAL UGANDA CONFERENCE').first()).toBeVisible({ timeout: 90_000 });
    await shot(page, '07-sign-off-report', 1440, 'light', true);
    await page.getByRole('button', { name: 'Confirm', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Yes, confirm' }).click();
    await expect(page.getByText('Confirmed. Your confirmation is recorded on the report.')).toBeVisible({ timeout: 60_000 });

    const after = (await get(request, alice, `/submissions/${target.id}`)).submission;
    expect(after.sign_off.pastor?.by).toBe('Pr. Alice Ssemakula');
    const left = (await get(request, alice, '/sign-offs/pending')).data as Json[];
    expect(left.map((r) => r.id)).not.toContain(target.id);
    expect(left.length).toBe(1);
    await page.goto('/sign-off', { waitUntil: 'domcontentloaded' });
    await expect(page.getByText('GALAMBA', { exact: false }).first()).toBeVisible({ timeout: 90_000 });
    await expect(page.getByText('BUWAMBO', { exact: false })).toHaveCount(0);
  });


  test('8. zone leader who is also a pastor: My district and My zone', async ({ page, request }) => {
    // No tinker: the demo seed gives a dual-hat zone leader both roles (zone_leader and district_pastor). zl.only@cuc.org is a zone leader
    // of the South Kampala Zone with a zone posting only, created on the scratch DB (the seed has none).
    const token = await tokenFor(request, ZONE_LEADER);
    const mine = (await get(request, token, '/my/forms')).data as Json[];
    expect(mine.some((i) => i.subject.type === 'district'), 'the dual-hat leader fills the district reports').toBe(true);
    expect(mine.some((i) => i.subject.type === 'zone'), 'and the zone report').toBe(true);
    const me = (await get(request, token, '/me')).user as Json;
    const district = me.postings[0].district.id as number;
    const own = (await get(request, token, `/submissions?year=2026&status=submitted,returned&district=${district}`)).meta.total as number;
    const zoneWide = (await get(request, token, '/submissions?year=2026&status=submitted,returned')).meta.total as number;
    expect(zoneWide, 'the zone holds more reports than the one district').toBeGreaterThan(own);

    const calls: URL[] = [];
    page.on('request', (r) => { const u = new URL(r.url()); if (u.pathname.endsWith('/submissions') && r.method() === 'GET') calls.push(u); });
    await openAs(page, request, ZONE_LEADER, '/reports');
    // the shell switch shows for a leader with a district
    await expect(page.getByRole('radio', { name: 'My district' })).toBeVisible({ timeout: 120_000 });
    await expect(page.getByRole('radio', { name: 'My zone' })).toBeVisible();
    await page.getByRole('radio', { name: 'My district' }).click();
    await expect(page.getByText('Sent and returned reports of your district', { exact: false })).toBeVisible({ timeout: 90_000 });
    await expect.poll(() => calls.some((u) => u.searchParams.get('district') === String(district) && u.searchParams.get('status') === 'submitted,returned'), { timeout: 60_000 }).toBe(true);
    expect(calls.filter((u) => u.searchParams.get('status') === 'submitted,returned').every((u) => u.searchParams.get('district') === String(district)), 'only the own district is asked for').toBe(true);
    await expect.poll(async () => (await page.getByRole('tab', { name: /^[A-Za-z]+ 2026(, \d+ reports?)?$/ }).evaluateAll((els) => els.map((e) => Number(/, (\d+) report/.exec(e.getAttribute('aria-label') ?? '')?.[1] ?? 0)))).reduce((a, b) => a + b, 0), { timeout: 60_000 }).toBe(own);
    // no report of another district of the zone is listed
    const others = ((await get(request, token, '/submissions?year=2026&status=submitted,returned&per_page=100')).data as Json[]).filter((r) => r.district_id && r.district_id !== district).slice(0, 5);
    expect(others.length, 'the zone has reports of other districts').toBeGreaterThan(0);
    for (const r of others) await expect(page.getByText(r.reference_no, { exact: false })).toHaveCount(0);
    await shot(page, '08-zone-leader-my-district-reports', 1440, 'light', true);

    // My zone: per-district figures and each district's forms, and nothing to fill
    await page.getByRole('link', { name: 'Home' }).click();
    await page.getByRole('radio', { name: 'My zone' }).click();
    await expect(page.getByText('Reports by district')).toBeVisible({ timeout: 120_000 });
    await expect(page.getByText(/Tithe received and remitted by district/)).toBeVisible();
    await expect(page.getByText(/Membership share by district/)).toBeVisible();
    for (const d of ['Bweyogere', 'Gayaza', 'Kireka Town']) await expect(page.getByText(d, { exact: true }).first()).toBeVisible();
    await expect(page.getByText(/Not due yet|Sent|On time/).first()).toBeVisible();
    await expect(page.getByText(/Missing · due 5 Jan 2027/)).toHaveCount(0);
    await expect(page.getByRole('button', { name: /^(Start report|Continue)$/ })).toHaveCount(0);
    await expect(page.getByText('Reminders')).toHaveCount(0);
    await shot(page, '08-zone-leader-my-zone-home', 1440, 'light', true);

    // My zone Reports: the zone's districts, each with its status
    await page.getByRole('link', { name: 'Reports' }).click();
    await expect(page.getByText('East Kampala Zone').first()).toBeVisible({ timeout: 90_000 });
    await expect(page.getByText('Kireka Town').first()).toBeVisible({ timeout: 90_000 });
    // a report that is not due yet is not "Missing" (L171)
    await expect(page.getByText('Not due yet').first()).toBeVisible({ timeout: 60_000 });
    await expect(page.getByText(/Missing · due 5 Jan 2027/)).toHaveCount(0);
    await shot(page, '08-zone-leader-my-zone-reports', 1440, 'light', true);

    // My Forms in the zone view lists only the zone-level report (the Women's Ministries zone report, D65), none of the district's
    await page.getByRole('link', { name: 'My Forms' }).click();
    await expect(page.getByText(/Women/).first()).toBeVisible({ timeout: 90_000 });
    await expect(page.getByText('DISTRICT LEADER MONTHLY REPORT FORM')).toHaveCount(0);
    await shot(page, '08-zone-leader-my-zone-forms', 1440, 'light', true);

    // back in My district, My Forms lists the district's reports
    // (the switch shows on Home and Reports only, L185)
    await page.getByRole('link', { name: 'Home' }).click();
    await page.getByRole('radio', { name: 'My district' }).click();
    await page.getByRole('link', { name: 'My Forms' }).click();
    await expect(page.getByRole('tab', { name: /^Monthly/ })).toBeVisible({ timeout: 90_000 });
    await expect(page.getByRole('button', { name: /^Stewardship\/Development\/PGD: \d+ to send/ })).toBeVisible();
    await shot(page, '08-zone-leader-my-district-forms', 1440, 'light', true);

    // a zone leader with only a zone posting reaches the zone-level report in My Forms (D65)
    const zo = await tokenFor(request, ZONE_ONLY);
    const zoItems = (await get(request, zo, '/my/forms?include_past=1')).data as Json[];
    expect(zoItems.every((i) => i.subject.type === 'zone')).toBe(true);
    const open = zoItems.filter((i) => i.display_status !== 'submitted');
    console.log('zone-only items:', zoItems.map((i) => `${i.form.key} ${i.period.label} ${i.display_status}`).join('; '), '| open:', open.length);
    await openAs(page, request, ZONE_ONLY, '/forms');
    await expect(page.getByText(/Women/).first()).toBeVisible({ timeout: 120_000 });
    await expect(page.getByRole('link', { name: 'My Forms' })).toBeVisible();
    await expect(page.getByRole('radio', { name: 'My district' })).toHaveCount(0);
    await shot(page, '08-zone-only-my-forms', 1440, 'light', true);
  });

  test('9. station director: a station view only, no My Forms, no filling', async ({ page, request }) => {
    const token = await tokenFor(request, STATION);
    expect((await get(request, token, '/my/forms')).data, 'nothing to fill').toEqual([]);
    const me = (await get(request, token, '/me')).user as Json;
    expect(me.zone_leaderships[0].type).toBe('station');
    // filling is refused by the server too (a zone-level form of the station's zone)
    const zoneForm = await request.post(`${API}/forms/womens_ministries_q/periods/65/draft`, { headers: auth(token), data: {} });
    expect([403, 422]).toContain(zoneForm.status());

    await openAs(page, request, STATION, '/dashboard');
    await expect(page.getByText(/Welcome, /)).toBeVisible({ timeout: 120_000 });
    await expect(page.getByText(/^Station · /).first()).toBeVisible();
    for (const name of ['Home', 'Reports', 'Announcements']) await expect(page.getByRole('link', { name, exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: 'My Forms' })).toHaveCount(0);
    await expect(page.getByRole('radio', { name: 'My district' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: /^(Start report|Continue)$/ })).toHaveCount(0);
    await shot(page, '09-station-home', 1440, 'light', true);
    // the My Forms address shows nothing to fill
    await page.goto('/forms', { waitUntil: 'domcontentloaded' });
    await expect(page.getByText('Nothing to fill')).toBeVisible({ timeout: 90_000 });
    await expect(page.getByRole('button', { name: /^(Start report|Continue)$/ })).toHaveCount(0);
    await page.goto('/reports', { waitUntil: 'domcontentloaded' });
    await expect(page.getByText(/^Station · Reports$|Station/).first()).toBeVisible({ timeout: 90_000 });
    await shot(page, '09-station-reports', 1440, 'light', true);
  });


  test('10. phone, 390 px: My Forms, Reports with the strip at the chosen month, the edit sheet, no horizontal scroll', async ({ page, request }) => {
    await openAs(page, request, PASTOR, '/forms', 'light', 390, 844);
    await expect(page.getByRole('tab', { name: /^Monthly/ })).toBeVisible({ timeout: 120_000 });
    await expect(page.getByText('NEXT TO FINISH', { exact: false })).toBeVisible();
    // the filters are there on a phone too, the department cards and the reminders below them
    for (const name of [/^Monthly/, /^Quarterly/, /^Bi-annual/]) await expect(page.getByRole('tab', { name })).toBeVisible();
    await expect(page.getByText('Reminders and countdown')).toBeVisible();
    await expectNoHScroll(page, 'My Forms');
    await shot(page, '10-phone-my-forms', 390, 'light');

    await page.getByRole('link', { name: 'Reports' }).or(page.getByRole('button', { name: 'Reports' })).first().click().catch(() => undefined);
    await page.goto('/reports', { waitUntil: 'domcontentloaded' });
    const dec = page.getByRole('tab', { name: /^December 2026/ });
    await expect(dec).toBeVisible({ timeout: 120_000 });
    // the strip is scrolled so the chosen month is on screen
    await expect.poll(async () => { const b = await dec.boundingBox(); return !!b && b.x >= 0 && b.x + b.width <= 390 + 0.5; }, { timeout: 15_000 }).toBe(true);
    await expect(page.getByText(/^CUC-2026-/).first()).toBeVisible({ timeout: 90_000 });
    await expectNoHScroll(page, 'Reports');
    await shot(page, '10-phone-reports', 390, 'light');
    // pick an earlier month: still on screen and selected
    await page.getByRole('tab', { name: /^September 2026/ }).click();
    await expect(page.getByText('Fix and resend')).toHaveCount(0, { timeout: 60_000 });
    await expect(page.getByText(/^CUC-2026-/).first()).toBeVisible();
    await expect.poll(async () => { const b = await page.getByRole('tab', { name: /^September 2026/ }).boundingBox(); return !!b && b.x >= 0 && b.x + b.width <= 390.5; }).toBe(true);
    await expectNoHScroll(page, 'Reports, September');

    // the edit sheet on a phone (report 2 is editable: it was edited in test 5 and its window runs on)
    const mary = await tokenFor(request, PASTOR);
    const rep = (await get(request, mary, '/submissions?year=2026&status=submitted&month=2026-12')).data.find((r: Json) => r.form_key === 'church_monthly' && r.can?.edit) as Json;
    expect(rep, 'an editable report').toBeTruthy();
    await page.goto(`/forms/${rep.id}?edit=1`, { waitUntil: 'domcontentloaded' });
    await expect(page.getByText('You are editing a sent report')).toBeVisible({ timeout: 120_000 });
    await expectNoHScroll(page, 'edit mode');
    // a phone opens a church table church by church
    await page.getByRole('button', { name: /: (Not started|Started|Filled)$/ }).first().click({ timeout: 60_000 });
    const ss = page.getByLabel('Total sabbath school membership').first();
    await expect(ss).toBeVisible({ timeout: 60_000 });
    await typeInto(ss, '450');
    await page.getByRole('button', { name: /^Next: DECLARATION/ }).click();
    await page.getByRole('button', { name: /Review changes/ }).first().click();
    const sheet = page.getByRole('dialog');
    await expect(sheet.getByText('Check your changes')).toBeVisible({ timeout: 60_000 });
    const box = await sheet.boundingBox();
    expect(box!.x).toBeGreaterThanOrEqual(0);
    expect(box!.x + box!.width).toBeLessThanOrEqual(390.5);
    await expectNoHScroll(page, 'edit sheet');
    await shot(page, '10-phone-edit-sheet', 390, 'light');
    await sheet.getByRole('button', { name: 'Cancel' }).click();
  });

  for (const scheme of ['light', 'dark'] as const) {
    test(`shots: every changed screen at 1440 and 390 (${scheme})`, async ({ page, request }) => {
      test.setTimeout(900_000);
      const mary = await tokenFor(request, PASTOR);
      const rep = (await get(request, mary, '/submissions?year=2026&status=submitted&month=2026-12')).data.find((r: Json) => r.form_key === 'church_monthly' && r.can?.edit) as Json;
      // The pastor of Kireka (ekz) has a church report with every church filled and the warning on two churches, not yet sent.
      const draftId = await readyChurchDraft(request, ZONE_LEADER);
      const screens: { name: string; who: string; route: string; ready: RegExp | string; act?: (p: Page, size: { w: number }) => Promise<void> }[] = [
        { name: 's01-home', who: HOME_PASTOR, route: '/dashboard', ready: 'Tithe sent on and target' },
        { name: 's02-my-forms', who: PASTOR, route: '/forms', ready: 'Reminders and countdown' },
        { name: 's03-fill-church-switch', who: ZONE_LEADER, route: `/forms/${draftId}`, ready: 'Church by church', act: async (p) => {
          await p.getByRole('radio', { name: 'Church by church' }).click();
          await expect(p.getByText(/\d+ of \d+ churches filled/)).toBeVisible({ timeout: 60_000 });
        } },
        { name: 's04-preview-warnings', who: ZONE_LEADER, route: `/forms/${draftId}/preview`, ready: 'Preview and submit', act: async (p) => {
          await p.waitForTimeout(5000);
          const w = p.getByText('Sabbath school membership exceeds church membership.').first();
          await expect(w).toBeVisible({ timeout: 60_000 });
          await w.scrollIntoViewIfNeeded();
        } },
        { name: 's05-reports', who: PASTOR, route: '/reports', ready: /Edit window/ },
        { name: 's06-edit-sheet', who: PASTOR, route: `/forms/${rep.id}?edit=1`, ready: 'You are editing a sent report', act: async (p, size) => {
          if (size.w === 390) await p.getByRole('button', { name: /: (Not started|Started|Filled)$/ }).first().click();
          const ss = p.getByLabel('Total sabbath school membership').first();
          await typeInto(ss, '450');
          if (size.w === 390) await p.getByRole('button', { name: /^Next: DECLARATION/ }).click();
          await p.getByRole('button', { name: /Review changes/ }).first().click();
          await expect(p.getByRole('dialog').getByText('Check your changes')).toBeVisible({ timeout: 60_000 });
        } },
        { name: 's07-history-field-changes', who: PASTOR, route: `/reports/${rep.id}`, ready: 'History', act: async (p) => {
          const rows = p.getByRole('button', { name: /^edit\b/ });
          await expect(rows.first()).toBeVisible({ timeout: 60_000 });
          for (let i = 0; i < await rows.count(); i += 1) await rows.nth(i).click();
          const c = p.getByText(/ · Total sabbath school membership/).first();
          await expect(c).toBeVisible({ timeout: 60_000 });
          await c.scrollIntoViewIfNeeded();
        } },
        { name: 's08-sign-off-list', who: HOME_PASTOR, route: '/sign-off', ready: 'Waiting for your confirmation' },
        { name: 's09-zone-home', who: ZONE_LEADER, route: '/dashboard', ready: 'My zone', act: async (p) => {
          await p.getByRole('radio', { name: 'My zone' }).click();
          await expect(p.getByText('Reports by district')).toBeVisible({ timeout: 120_000 });
          await p.waitForTimeout(1500);
        } },
        { name: 's10-station-home', who: STATION, route: '/dashboard', ready: /^Station · /, act: (p) => p.waitForTimeout(4000) },
        { name: 's11-zone-only-forms', who: ZONE_ONLY, route: '/forms', ready: /Women/ },
      ];
      for (const size of [{ w: 1440, h: 1000 }, { w: 390, h: 844 }]) {
        for (const sc of screens) {
          await openAs(page, request, sc.who, sc.route, scheme, size.w, size.h);
          await expect(page.getByText(sc.ready).first()).toBeVisible({ timeout: 150_000 });
          await page.waitForTimeout(1500);
          if (sc.act) await sc.act(page, { w: size.w });
          await shot(page, sc.name, size.w, scheme);
          if (size.w === 390 && sc.name !== 's06-edit-sheet' && sc.name !== 's04-preview-warnings') await expectNoHScroll(page, sc.name);
        }
      }
    });
  }

});
