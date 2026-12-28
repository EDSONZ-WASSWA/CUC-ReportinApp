import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { expect as baseExpect, test, type APIRequestContext, type Browser, type BrowserContext, type Page } from '@playwright/test';

/**
 * Phase 8 officer screens against a real API and a scratch database (no mocks). Skipped unless P8_E2E=1.
 *   P8_E2E=1 E2E_BASE_URL=http://127.0.0.1:8082 E2E_API_BASE_URL=http://127.0.0.1:8004/api/v1 \
 *     npx playwright test e2e/p8-real.spec.ts --project=desktop
 * The scratch database (P8_DB, a name ending in "p8shots") holds the demo seed (password demo123). Serve a web
 * export built against the API at E2E_BASE_URL; run the API with its router script (php -S ... public/index.php).
 * The spec renames a district, changes a church type and waives reports, and puts each back.
 * Output: design/p8/final (gitignored), with the figures in facts.json.
 */
const ENABLED = !!process.env.P8_E2E;
const API = process.env.E2E_API_BASE_URL ?? 'http://127.0.0.1:8004/api/v1';
const BASE = process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8082';
const DB = process.env.P8_DB ?? 'cuc_v3_p8shots';
const MARIADB = process.env.P8_MARIADB ?? 'C:/Program Files/MariaDB 13.0/bin/mariadb.exe';
const OUT = process.env.P8_REAL_DIR ?? path.resolve(__dirname, '../../design/p8/final');
const PASSWORD = 'demo123';
const SLOW = 240_000;
const expect = baseExpect.configure({ timeout: SLOW });

// Real data: a district of Central Kampala Zone with a full third quarter.
const ZONE = 'Central Kampala Zone';
const DISTRICT = 'Makerere';
const TREASURERS_ZONE = 'East Kampala Zone';
const TREASURERS_DISTRICT = 'Kireka';

// ---- helpers ----------------------------------------------------------------------------------------------

function sql(query: string): string[][] {
  if (!DB.endsWith('p8shots')) throw new Error(`refusing database ${DB}`);
  const out = execFileSync(MARIADB, ['--skip-ssl', '-uroot', '--batch', '--raw', '-N', DB, '-e', query], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  return out.split(/\r?\n/).filter(Boolean).map((l) => l.split('\t'));
}

function fact(key: string, value: unknown) {
  fs.mkdirSync(OUT, { recursive: true });
  const file = path.join(OUT, 'facts.json');
  const all = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : {};
  all[key] = value;
  fs.writeFileSync(file, JSON.stringify(all, null, 2));
  console.log(`FACT ${key} ${JSON.stringify(value)}`);
}

const tokens = new Map<string, string>();
async function tokenFor(request: APIRequestContext, who: string): Promise<string> {
  const known = tokens.get(who);
  if (known) return known;
  const res = await request.post(`${API}/auth/login`, { data: { identifier: `${who}@cuc.org`, password: PASSWORD, device_name: 'p8-real' }, headers: { Accept: 'application/json' }, timeout: SLOW });
  expect(res.status(), `sign-in ${who}`).toBe(200);
  const token = (await res.json()).token as string;
  tokens.set(who, token);
  return token;
}

async function call(request: APIRequestContext, who: string, method: 'GET' | 'POST' | 'DELETE', url: string, data?: unknown, headers: Record<string, string> = {}) {
  const res = await request.fetch(`${API}/${url}`, {
    method, data: data as object | undefined, timeout: SLOW,
    headers: { Accept: 'application/json', Authorization: `Bearer ${await tokenFor(request, who)}`, ...headers },
  });
  const text = await res.text();
  let body: any = null;
  try { body = JSON.parse(text); } catch { body = text; }
  return { status: res.status(), body, headers: res.headers() };
}
const get = async (request: APIRequestContext, who: string, url: string) => {
  const res = await call(request, who, 'GET', url);
  expect(res.status, `GET ${url} as ${who}`).toBe(200);
  return res.body;
};

type Session = { page: Page; context: BrowserContext; errors: string[]; calls: string[] };

/** A fresh browser context signed in as `who`, with the console and page errors and the API calls it made. */
async function open(browser: Browser, request: APIRequestContext, who: string, route: string, opts: { width?: number; height?: number; scheme?: 'light' | 'dark' } = {}): Promise<Session> {
  const token = await tokenFor(request, who);
  const context = await browser.newContext({ baseURL: BASE, viewport: { width: opts.width ?? 1440, height: opts.height ?? 1600 }, colorScheme: opts.scheme ?? 'light', acceptDownloads: true });
  await context.addInitScript(([api, t]) => {
    window.localStorage.setItem('api_base', api);
    if (!window.sessionStorage.getItem('seeded')) { window.localStorage.setItem('auth.token', t); window.sessionStorage.setItem('seeded', '1'); }
  }, [API, token] as const);
  const page = await context.newPage();
  const errors: string[] = [];
  const calls: string[] = [];
  page.on('pageerror', (e) => errors.push(`pageerror: ${e.message}`));
  page.on('console', (m) => { if (m.type() === 'error') errors.push(`console: ${m.text()}`); });
  page.on('request', (r) => { if (r.url().startsWith(API)) calls.push(`${r.method()} ${r.url().slice(API.length + 1)}`); });
  await page.goto(route, { waitUntil: 'domcontentloaded' });
  return { page, context, errors, calls };
}

const lastCall = (calls: string[], prefix: string) => calls.filter((c) => c.startsWith(prefix)).pop() ?? '';

async function choose(page: Page, label: string, option: string | RegExp) {
  await page.getByRole('button', { name: new RegExp(`^${label}: `) }).click();
  await page.getByRole('button', { name: option, exact: typeof option === 'string' }).last().click();
}

async function settle(page: Page, calls: string[], quiet = 4000) {
  let seen = -1;
  while (seen !== calls.length) { seen = calls.length; await page.waitForTimeout(quiet); }
  await page.waitForLoadState('networkidle', { timeout: SLOW });
}

const shot = (page: Page, name: string) => page.screenshot({ path: path.join(OUT, `${name}.png`) });

/** The cells of an .xlsx, read by openpyxl. */
function xlsxRows(file: string): { sheets: string[]; rows: (string | null)[][] } {
  const script = 'import sys,json,openpyxl\nwb=openpyxl.load_workbook(sys.argv[1])\nprint(json.dumps({"sheets":wb.sheetnames,"rows":[[None if c is None else str(c) for c in r] for r in wb.worksheets[0].iter_rows(values_only=True)]}))';
  return JSON.parse(execFileSync('python', ['-I', '-c', script, file], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
}

const entriesOf = (roster: any) => roster.zones.flatMap((z: any) => [
  ...z.forms.map((e: any) => ({ ...e, zone: z.name, place: z.name, subject_type: 'zone', subject_id: z.id })),
  ...z.districts.flatMap((d: any) => d.forms.map((e: any) => ({ ...e, zone: z.name, place: d.name, subject_type: 'district', subject_id: d.id }))),
]);

const districtId = () => Number(sql(`select id from districts where name='${DISTRICT}' and deleted_at is null`)[0]![0]);
const zoneId = () => Number(sql(`select id from zones where name='${ZONE}' and deleted_at is null`)[0]![0]);
const q3 = () => Number(sql("select id from periods where cycle='quarterly' and year=2026 and number=3")[0]![0]);

// ---- checks -----------------------------------------------------------------------------------------------

test.describe('phase 8 real API', () => {
  test.skip(!ENABLED, 'P8_E2E=1 turns on the real-API run');
  test.setTimeout(1_800_000);
  test.use({ actionTimeout: 120_000 });
  test.beforeAll(() => fs.mkdirSync(OUT, { recursive: true }));

  test('1. officer Home: the cascade, the bars, the windows', async ({ browser, request }) => {
    const { page, context, calls, errors } = await open(browser, request, 'president', '/dashboard', { height: 2000 });
    const answers: Record<string, any> = {};
    const level = async (name: string) => {
      await settle(page, calls);
      const query = lastCall(calls, 'GET dashboard').split('?')[1]!;
      const body = await get(request, 'president', `dashboard?${query}`);
      answers[name] = {
        query, level: body.context.level,
        cards: body.kpis.map((k: any) => ({ key: k.key, value: k.value, available: k.available, place: k.place, target: k.target })),
        bars: ['tithe_by_zone', 'tithe_by_district', 'tithe_by_church'].filter((k) => body[k]),
      };
      await shot(page, `c1-home-${name}`);
      return body;
    };

    await expect(page.getByText('Whole conference').first()).toBeVisible();
    await expect(page.getByText(/Tithe received and remitted by zone/)).toBeVisible();
    const first = lastCall(calls, 'GET dashboard');
    expect(first).toContain('range=year');
    expect(first, 'the first request names no year (L232.2)').not.toMatch(/[?&]year=/);
    const conf = await level('conference');
    await expect(page.getByRole('button', { name: `Year: ${conf.context.year}` })).toBeVisible();

    await choose(page, 'Zone', ZONE);
    await expect(page.getByText(/Tithe received and remitted by district/)).toBeVisible();
    await expect(page.getByText(ZONE, { exact: true }).first()).toBeVisible();
    await level('zone');

    await choose(page, 'District', DISTRICT);
    await expect(page.getByText(/Tithe received and remitted by church/)).toBeVisible();
    await expect(page.getByText(`${DISTRICT} district`).first()).toBeVisible();
    await level('district');

    const churches = (await get(request, 'president', `churches?district=${districtId()}&active=1`));
    const churchName = (churches.data ?? churches)[0].name as string;
    await choose(page, 'Church', churchName);
    await expect(page.getByText(/Tithe received and remitted by church/)).toHaveCount(0);
    const church = await level('church');
    await expect(page.getByText(/Tithe received and remitted by/)).toHaveCount(0);
    await expect(page.getByText(/Membership and baptisms by quarter/)).toBeVisible();
    expect(church.kpis.find((k: any) => k.key === 'reports_submitted').place).toMatchObject({ type: 'district', name: DISTRICT });
    await expect(page.getByText(`${DISTRICT} district`).first()).toBeVisible();
    const unavailable = church.kpis.filter((k: any) => k.available === false).map((k: any) => k.key);
    await expect(page.getByText('Not available for one church')).toHaveCount(unavailable.length);
    answers.church.name = churchName;
    answers.church.unavailable = unavailable;

    // Windows: a quarter and a month, at the district level.
    await choose(page, 'Church', 'All');
    await choose(page, 'Month or quarter', 'Q3 2026');
    await settle(page, calls);
    answers.windowQuarter = lastCall(calls, 'GET dashboard');
    expect(answers.windowQuarter).toContain(`range=quarter&period=${q3()}`);
    await shot(page, 'c1-home-quarter');
    await choose(page, 'Month or quarter', /Nov/);
    await settle(page, calls);
    answers.windowMonth = lastCall(calls, 'GET dashboard');
    expect(answers.windowMonth).toContain('range=month&month=2026-11');
    await expect(page.getByText('Quarterly figure').first()).toBeVisible();
    await shot(page, 'c1-home-month');
    expect(errors).toEqual([]);
    fact('check1.levels', answers);
    await context.close();
  });

  test('1b. district and quarter figures against the database, and the tithe target', async ({ request }) => {
    const d = districtId();
    const period = q3();
    const body = await get(request, 'president', `dashboard?range=quarter&period=${period}&zone=${zoneId()}&district=${d}`);
    const card = (k: string) => body.kpis.find((c: any) => c.key === k);
    const metric = (field: string) => Number(sql(`select coalesce(sum(m.value_num),0) from metrics m join submissions s on s.id=m.submission_id where m.district_id=${d} and m.period_id=${period} and m.field_key='${field}' and m.church_id is not null and m.deleted_at is null and s.deleted_at is null and s.status='submitted'`)[0]![0]);
    const answersSum = (form: string, table: string, field: string) => sql(`select s.answers from submissions s join forms f on f.id=s.form_id where f.\`key\`='${form}' and s.district_id=${d} and s.period_id=${period} and s.status='submitted' and s.deleted_at is null`)
      .reduce((sum, [a]) => sum + Object.entries((JSON.parse(a!)[table] ?? {}) as Record<string, any>).filter(([key]) => !key.startsWith('_')).reduce((n: number, [, row]: [string, any]) => n + Number(row?.[field] ?? 0), 0), 0);
    const out = {
      district: DISTRICT, period: 'Q3 2026',
      api: { tithe: card('tithe').value, membership: card('membership').value },
      metrics: { tithe: metric('tithe.total_received'), membership: metric('stats.6') },
      answers: { tithe: answersSum('church_tithe_q', 'tithe', 'total_received'), membership: answersSum('secretary_stats_q', 'stats', '6') },
      target: card('tithe').target,
      targetMetrics: metric('tithe.quarterly_target'),
    };
    fact('check1.database', out);
    expect(Number(out.api.tithe)).toBe(out.metrics.tithe);
    expect(Number(out.api.membership)).toBe(out.metrics.membership);
    expect(out.answers).toEqual(out.metrics);
    expect(Number(out.target.amount)).toBe(out.targetMetrics);
  });

  test('1c. GET /dashboard twice at each place level, timed', async ({ request }) => {
    const d = districtId();
    const church = sql(`select id from churches where district_id=${d} and deleted_at is null order by sort,name limit 1`)[0]![0];
    const z = zoneId();
    const urls = { conference: '', zone: `&zone=${z}`, district: `&zone=${z}&district=${d}`, church: `&zone=${z}&district=${d}&church=${church}` };
    await tokenFor(request, 'president');
    const times: Record<string, number[]> = {};
    for (const [name, place] of Object.entries(urls)) {
      times[name] = [];
      for (let i = 0; i < 2; i++) {
        const t = Date.now();
        await get(request, 'president', `dashboard?range=year${place}`);
        times[name].push(Date.now() - t);
      }
    }
    fact('check1.timingsMs', times);
  });

  test('2. routed cards for the three officers', async ({ browser, request }) => {
    const out: Record<string, any> = {};
    for (const who of ['president', 'secretary', 'treasurer']) {
      const routed = await get(request, who, 'reports/routed');
      const cards = routed.offices.flatMap((o: any) => o.cards);
      const { page, context, errors } = await open(browser, request, who, '/reports', { height: 2400 });
      for (const c of cards) await expect(page.getByText(c.form.display_name ?? c.form.title, { exact: true }).first()).toBeVisible();
      await expect(page.getByText("Your office's own report is not ready yet", { exact: false })).toHaveCount(who === 'treasurer' ? 1 : 0);
      await shot(page, `c2-cards-${who}`);
      expect(errors).toEqual([]);
      await context.close();
      out[who] = cards.map((c: any) => ({ form: c.form.key, sections: c.sections, period: c.period?.label, counts: c.counts }));
    }
    expect(out.president.map((c: any) => c.form).sort()).toEqual(['church_monthly', 'district_monthly']);
    expect(out.president.every((c: any) => c.sections === null)).toBe(true);
    expect(out.secretary.map((c: any) => c.form).sort()).toEqual(['district_monthly', 'secretary_stats_q']);
    expect(out.secretary.find((c: any) => c.form === 'district_monthly').sections.length).toBeGreaterThan(0);
    expect(out.treasurer.map((c: any) => c.form)).toEqual(['district_monthly']);
    expect(out.treasurer[0].sections.length).toBeGreaterThan(0);

    const card = out.president.find((c: any) => c.form === 'church_monthly');
    expect(card.counts.expected).toBe(card.counts.sent + card.counts.late + card.counts.not_submitted + card.counts.not_due);
    const roster = await get(request, 'president', 'submissions/roster?month=2026-12&form=church_monthly');
    out.rosterForChurchMonthlyDecember = roster.totals;
    for (const k of ['expected', 'sent', 'late', 'not_submitted', 'not_due', 'waived', 'returned']) expect(roster.totals[k], k).toBe(card.counts[k]);
    fact('check2', out);
  });

  test('3. the roster: My office, All departments, a department, one form, the side panel', async ({ browser, request }) => {
    const { page, context, calls, errors } = await open(browser, request, 'president', '/reports', { height: 2400 });
    const out: Record<string, any> = {};
    await expect(page.getByRole('button', { name: 'Department: My office' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Month or quarter: Quarter 4' })).toBeVisible();
    await expect(page.getByText(/\d+ \/ \d+ submitted/).first()).toBeVisible();
    out.default = lastCall(calls, 'GET submissions/roster?');
    expect(out.default).toContain('unit=received');
    expect(out.default).toContain('quarter=2026-Q4');

    await choose(page, 'Department', 'All departments');
    await settle(page, calls);
    out.all = lastCall(calls, 'GET submissions/roster?');
    expect(out.all).not.toMatch(/unit=|department=/);

    const dept = 'Youth/Chaplaincy/Music';
    await choose(page, 'Department', dept);
    await settle(page, calls);
    out.department = { name: dept, call: lastCall(calls, 'GET submissions/roster?') };
    expect(out.department.call).toContain('department=');
    expect(out.department.call).not.toContain('unit=');
    await shot(page, 'c3-roster-department');

    await choose(page, 'Department', 'My office');
    await choose(page, 'Form', "Monthly Church Statistics (President's Office)");
    await settle(page, calls);
    out.form = lastCall(calls, 'GET submissions/roster?');
    expect(out.form).toContain('form=church_monthly');
    await expect(page.getByRole('button', { name: /^Waive: District Pastor's Monthly/ })).toHaveCount(0);
    const download = page.waitForEvent('download', { timeout: SLOW });
    await page.getByRole('button', { name: 'Export Excel' }).click();
    const file = path.join(OUT, 'c3-roster-church_monthly.xlsx');
    await (await download).saveAs(file);
    const x = xlsxRows(file);
    out.formFile = { rows: x.rows.length - 1, forms: [...new Set(x.rows.slice(1).map((r) => r[2]))], call: lastCall(calls, 'GET submissions/roster.xlsx') };
    expect(out.formFile.forms).toHaveLength(1);
    expect(out.formFile.call).toContain('form=church_monthly');

    await page.getByRole('button', { name: /: Submitted$/ }).first().click();
    await expect(page.getByText('Open full report')).toBeVisible();
    await settle(page, calls);
    await shot(page, 'c3-side-panel');
    out.panelCall = calls.filter((c) => /submissions\/\d+\/paper/.test(c)).pop();
    expect(out.panelCall).toBeTruthy();
    expect(page.url()).toMatch(/\/reports$/);
    expect(errors).toEqual([]);
    fact('check3', out);
    await context.close();
  });

  test('4. waive and undo', async ({ browser, request }) => {
    const out: Record<string, any> = {};
    const rosterUrl = `submissions/roster?unit=received&quarter=2026-Q4&zone=${zoneId()}`;
    const before = await get(request, 'president', rosterUrl);
    const entry = entriesOf(before).find((e: any) => e.form.key === 'church_monthly' && e.status === 'not_submitted' && e.can_waive);
    const formName = entry.form.display_name ?? entry.form.title;
    const what = `${formName} · ${entry.place} · ${entry.period.label}`;
    const reason = 'P8 check: no report expected this month.';
    const counts = async () => (await get(request, 'president', rosterUrl)).totals;
    const cardCounts = async () => (await get(request, 'president', 'reports/routed')).offices[0].cards.find((c: any) => c.form.key === 'church_monthly').counts;
    const waiversBefore = Number(sql('select count(*) from period_waivers where deleted_at is null')[0]![0]);
    out.entry = what;
    out.before = { roster: before.totals, card: await cardCounts() };

    const { page, context, calls, errors } = await open(browser, request, 'president', '/reports', { height: 2400 });
    try {
      await choose(page, 'Zone', ZONE);
      await settle(page, calls);
      await page.getByRole('button', { name: `Waive: ${what}` }).click();
      await page.getByRole('textbox', { name: 'Reason' }).fill(reason);
      await page.getByRole('button', { name: 'Waive', exact: true }).last().click();
      await expect(page.getByText(`Waived: ${reason}`)).toBeVisible();
      await settle(page, calls);
      out.waived = { roster: await counts(), card: await cardCounts() };
      await expect(page.getByText(/1 waived/).first()).toBeVisible();
      await shot(page, 'c4-waived-roster');
      expect(out.waived.roster.waived).toBe(before.totals.waived + 1);
      expect(out.waived.roster.not_submitted).toBe(before.totals.not_submitted - 1);
      expect(out.waived.roster.expected).toBe(before.totals.expected - 1);

      await page.getByRole('button', { name: `Undo waiver: ${what}` }).click();
      await expect(page.getByText(`Waived: ${reason}`)).toHaveCount(0);
      await settle(page, calls);
      out.undone = { roster: await counts(), card: await cardCounts() };
      expect(out.undone.roster).toEqual(before.totals);

      // L235.5: the card shows the latest period (December, not yet due). Its entry is waived on screen, from the panel
      // its row opens, never from the row itself.
      const monthUrl = `submissions/roster?month=2026-12&form=church_monthly&zone=${zoneId()}`;
      const december = entriesOf(await get(request, 'president', monthUrl)).find((e: any) => e.status === 'not_due' && e.can_waive);
      expect(december, 'a December entry that can be waived').toBeTruthy();
      const decemberName = december.form.display_name ?? december.form.title;
      const decemberWhat = `${decemberName} · ${december.place} · ${december.period.label}`;
      out.december = decemberWhat;
      await choose(page, 'Form', "Monthly Church Statistics (President's Office)");
      await choose(page, 'Month or quarter', /^Dec/);
      await settle(page, calls);
      await expect(page.getByRole('button', { name: /^Waive: / })).toHaveCount(0);
      await page.getByRole('button', { name: `${decemberName} ${december.period.label}: `, expanded: false }).first().click();
      await shot(page, 'c4-not-due-panel');
      await page.getByRole('button', { name: `Waive: ${decemberWhat}` }).click();
      await page.getByRole('textbox', { name: 'Reason' }).fill(reason);
      await page.getByRole('button', { name: 'Waive', exact: true }).last().click();
      await expect(page.getByText(`Waived: ${reason}`)).toBeVisible();
      await settle(page, calls);
      await shot(page, 'c4-waived-not-due');
      out.cardWaived = await cardCounts();
      expect(out.cardWaived.waived).toBe(out.before.card.waived + 1);
      expect(out.cardWaived.not_due).toBe(out.before.card.not_due - 1);
      expect(out.cardWaived.expected).toBe(out.before.card.expected - 1);
      await page.reload();
      await expect(page.getByLabel('Waived: 1').first()).toBeVisible();
      await shot(page, 'c4-card-waived');
      await choose(page, 'Zone', ZONE);
      await choose(page, 'Form', "Monthly Church Statistics (President's Office)");
      await choose(page, 'Month or quarter', /^Dec/);
      await page.getByRole('button', { name: `Undo waiver: ${decemberWhat}` }).click();
      await expect(page.getByText(`Waived: ${reason}`)).toHaveCount(0);
      await settle(page, calls);
      out.cardUndone = await cardCounts();
      expect(out.cardUndone).toEqual(out.before.card);
      expect(errors).toEqual([]);
    } finally {
      // whatever step failed, no waiver of this check stays behind
      for (const url of [rosterUrl, 'submissions/roster?month=2026-12&form=church_monthly']) {
        for (const e of entriesOf(await get(request, 'president', url)).filter((x: any) => x.waiver?.reason === reason)) await call(request, 'president', 'DELETE', `waivers/${e.waiver.id}`);
      }
      await context.close();
    }

    // A director on a form it does not receive.
    const yRoster = await get(request, 'youth', 'submissions/roster?unit=mine&quarter=2026-Q4');
    const yEntries = entriesOf(yRoster);
    out.youthForms = [...new Set(yEntries.map((e: any) => `${e.form.key} can_waive=${e.can_waive}`))];
    const yPresident = entriesOf(await get(request, 'youth', 'submissions/roster?department=president&quarter=2026-Q4'));
    out.youthOtherDepartmentEntries = yPresident.length;
    expect(yPresident.filter((e: any) => e.can_waive)).toEqual([]);
    const refused = await call(request, 'youth', 'POST', 'waivers', { form_id: entry.form.id, period_id: entry.period.id, subject_type: entry.subject_type, subject_id: entry.subject_id, reason });
    out.youthPost = { status: refused.status, code: refused.body?.error?.code };
    expect(refused.status).toBe(403);
    const y = await open(browser, request, 'youth', '/reports', { height: 2400 });
    await expect(y.page.getByText(/\d+ \/ \d+ submitted/).first()).toBeVisible();
    await settle(y.page, y.calls);
    await expect(y.page.getByRole('button', { name: new RegExp(`^Waive: ${formName}`) })).toHaveCount(0);
    await y.context.close();
    out.activeWaivers = { before: waiversBefore, after: Number(sql('select count(*) from period_waivers where deleted_at is null')[0]![0]) };
    expect(out.activeWaivers.after).toBe(waiversBefore);
    fact('check4', out);
  });

  test('5. the roster Excel, and late only', async ({ browser, request }) => {
    const { page, context, calls, errors } = await open(browser, request, 'president', '/reports', { height: 2400 });
    const out: Record<string, any> = {};
    await expect(page.getByText(/\d+ \/ \d+ submitted/).first()).toBeVisible();
    const download = page.waitForEvent('download', { timeout: SLOW });
    await page.getByRole('button', { name: 'Export Excel' }).click();
    const d = await download;
    const file = path.join(OUT, 'c5-roster-my-office.xlsx');
    await d.saveAs(file);
    const x = xlsxRows(file);
    const [head, ...rows] = x.rows;
    const roster = await get(request, 'president', 'submissions/roster?unit=received&quarter=2026-Q4');
    const tally: Record<string, number> = {};
    for (const r of rows) tally[r[5]!] = (tally[r[5]!] ?? 0) + 1;
    out.file = { name: d.suggestedFilename(), sheets: x.sheets, columns: head, rows: rows.length, statuses: tally, cellsSayingLate: x.rows.flat().filter((c) => /\blate/i.test(c ?? '')).length, rosterTotals: roster.totals };
    expect(x.sheets).toEqual(['Reports']);
    expect(head).toEqual(['Zone', 'District', 'Form', 'Period', 'Due on', 'Status', 'Reference', 'Submitted at', 'Received at']);
    expect(out.file.cellsSayingLate).toBe(0);
    expect(tally.Submitted).toBe(roster.totals.sent + roster.totals.late);

    await choose(page, 'Status', 'Submitted late');
    await settle(page, calls);
    await expect(page.getByRole('button', { name: 'Export Excel' })).toHaveCount(0);
    await expect(page.getByText('Export is not offered while only late reports are shown', { exact: false })).toBeVisible();
    await shot(page, 'c5-late-only');
    const direct = await call(request, 'president', 'GET', 'submissions/roster.xlsx?unit=received&quarter=2026-Q4&status=late');
    out.lateOnly = { status: direct.status, error: direct.body?.error?.code, details: direct.body?.error?.details };
    expect(direct.status).toBe(422);
    expect(direct.body.error.code).toBe('late_not_exportable');
    expect(errors).toEqual([]);
    fact('check5', out);
    await context.close();
  });

  test('6. Churches: the district page, a rename and a church type, and the register', async ({ browser, request }) => {
    const out: Record<string, any> = {};
    const d = districtId();
    const data = await get(request, 'president', `districts/${d}`);
    const church = data.churches[0];
    const types = data.meta.types.church.filter((t: any) => !t.retired_on);
    const oldType = types.find((t: any) => t.key === church.type);
    const newType = types.find((t: any) => t.key !== church.type);
    const lastAudit = Number(sql('select coalesce(max(id),0) from audit_logs')[0]![0]);
    const row = () => ({ district: sql(`select name,ifnull(type,'NULL') from districts where id=${d}`)[0], church: sql(`select name,type,sort,ifnull(retired_on,'NULL') from churches where id=${church.id}`)[0] });
    out.before = row();
    const renamed = `${DISTRICT} P8 check`;

    const { page, context, calls, errors } = await open(browser, request, 'president', '/churches', { height: 2200 });
    await page.getByText(ZONE, { exact: true }).first().click();
    await page.getByRole('button', { name: DISTRICT, exact: true }).first().click();
    await expect(page.getByText('District pastor', { exact: true }).first()).toBeVisible();
    await expect(page.getByText(data.heading_pastor ? data.heading_pastor.name : 'No district pastor').first()).toBeVisible();
    out.page = { heading: data.heading_pastor?.name ?? null, others: data.pastors.filter((p: any) => p.user_id !== data.heading_pastor?.user_id).map((p: any) => `${p.name} (${p.position})`), churches: data.churches.length, can: data.can };
    await settle(page, calls);
    await shot(page, 'c6-district-page');
    for (const label of ['Add church', 'Retire', 'Active']) await expect(page.getByText(label, { exact: true })).toHaveCount(0);

    const rename = async (from: string, to: string) => {
      await page.getByRole('button', { name: `Edit: ${from}`, exact: true }).click();
      await page.getByRole('textbox', { name: 'District name' }).fill(to);
      await expect(page.getByText('Active', { exact: true })).toHaveCount(0);
      await page.getByRole('button', { name: 'Save', exact: true }).click();
      await expect(page.getByRole('button', { name: `Edit: ${to}`, exact: true })).toBeVisible();
    };
    const retype = async (to: string) => {
      await page.getByRole('button', { name: `Edit: ${church.name}`, exact: true }).click();
      await choose(page, 'Type', to);
      await expect(page.getByText('Active', { exact: true })).toHaveCount(0);
      await page.getByRole('button', { name: 'Save', exact: true }).click();
      await expect(page.getByRole('textbox', { name: 'Church name' })).toHaveCount(0);
      await settle(page, calls);
    };
    try {
      await rename(DISTRICT, renamed);
      await retype(newType.name);
      out.changed = row();
      expect(out.changed.district![0]).toBe(renamed);
      expect(out.changed.church![1]).toBe(newType.key);
    } finally {
      if (sql(`select name from districts where id=${d}`)[0]![0] !== DISTRICT) await rename(renamed, DISTRICT);
      if (sql(`select type from churches where id=${church.id}`)[0]![0] !== church.type) await retype(oldType.name);
    }
    out.restored = row();
    expect(out.restored).toEqual(out.before);
    out.audit = sql(`select action,subject_id,user_id,meta from audit_logs where id>${lastAudit} and action in ('district.update','church.update') order by id`).map(([action, subject, user, meta]) => ({ action, subject, user, meta: JSON.parse(meta!) }));
    expect(out.audit.map((a: any) => a.action)).toEqual(['district.update', 'church.update', 'district.update', 'church.update']);
    expect(out.audit.every((a: any) => a.meta.via === 'officer')).toBe(true);
    expect(errors).toEqual([]);
    await context.close();

    const admin = await open(browser, request, 'admin', '/churches', { height: 2000 });
    const add = admin.page.getByRole('button', { name: 'Add church' });
    await expect(add).toBeDisabled();
    await expect(admin.page.getByText('Choose a district first')).toBeVisible();
    await shot(admin.page, 'c6-admin-register');
    await admin.page.getByRole('button', { name: ZONE, exact: true }).click();
    await admin.page.getByRole('button', { name: DISTRICT, exact: true }).click();
    await expect(add).toBeEnabled();
    await admin.page.getByRole('button', { name: new RegExp(`^${church.name} `) }).first().click();
    await expect(admin.page.getByText('Active', { exact: true }).first()).toBeVisible();
    await shot(admin.page, 'c6-admin-edit');
    out.admin = 'Add church disabled until a district is chosen, enabled after; editor has Active';
    expect(admin.errors).toEqual([]);
    await admin.context.close();
    fact('check6', out);
  });

  test('7. Staff: filters, load more, the fields', async ({ browser, request }) => {
    const out: Record<string, any> = {};
    const { page, context, calls, errors } = await open(browser, request, 'president', '/staff', { height: 3000 });
    const shown = async () => { await settle(page, calls); return page.getByText(/^\d+ of \d+$/).first().innerText(); };
    out.all = await shown();
    out.approvedInDb = Number(sql("select count(*) from users u where u.status='approved' and u.deleted_at is null and u.conference_id=1")[0]![0]);
    await page.getByRole('button', { name: 'Load more' }).click();
    await expect(page.getByText(/^(\d+) of \1$/)).toBeVisible();
    out.afterLoadMore = await shown();
    await expect(page.getByRole('button', { name: 'Load more' })).toHaveCount(0);
    for (const h of ['Name', 'Roles', 'Postings', 'Phone', 'Email']) await expect(page.getByText(h, { exact: true }).first()).toBeVisible();
    for (const h of ['Status', 'Last sign-in', 'Device']) await expect(page.getByText(h, { exact: true })).toHaveCount(0);
    const api = await get(request, 'president', 'staff');
    out.rowKeys = Object.keys(api.data[0]).sort();
    out.meta = api.meta;
    expect(out.rowKeys).toEqual(['email', 'id', 'name', 'phone', 'postings', 'roles']);

    await choose(page, 'Zone', ZONE);
    out.zone = await shown();
    await choose(page, 'District', DISTRICT);
    out.district = await shown();
    await choose(page, 'Role', /Treasurer$/i);
    await settle(page, calls);
    out.combinedCall = lastCall(calls, 'GET staff');
    await expect(page.getByText('No one matches these filters.')).toBeVisible();
    await shot(page, 'c7-staff-no-match');
    expect(out.combinedCall).toContain('role=church_treasurer');
    expect(out.combinedCall).toContain(`zone=${zoneId()}`);
    expect(out.combinedCall).toContain(`district=${districtId()}`);
    for (const [k, q] of Object.entries({ zone: `zone=${zoneId()}`, district: `district=${districtId()}`, role: 'role=church_treasurer' })) {
      out[`apiTotal_${k}`] = (await get(request, 'president', `staff?${q}`)).meta.total;
    }
    expect(out.zone).toContain(`of ${out.apiTotal_zone}`);
    expect(out.district).toContain(`of ${out.apiTotal_district}`);

    // All seeded church treasurers serve churches of one district: the three filters together list them.
    await choose(page, 'Zone', TREASURERS_ZONE);
    await choose(page, 'District', TREASURERS_DISTRICT);
    out.threeFilters = await shown();
    out.threeFiltersCall = lastCall(calls, 'GET staff');
    expect(out.threeFiltersCall).toContain('role=church_treasurer');
    expect(out.threeFilters).toBe(`${out.apiTotal_role} of ${out.apiTotal_role}`);
    await shot(page, 'c7-staff-zone-district-role');
    expect(errors).toEqual([]);
    fact('check7', out);
    await context.close();
  });

  test('8. the admin guard', async ({ browser, request }) => {
    const out: Record<string, any> = {};
    const routes = ['/admin/users', '/admin/settings', '/approvals', '/backups'];
    for (const who of ['president', 'admin']) {
      const { page, context, calls } = await open(browser, request, who, '/dashboard');
      for (const route of routes) {
        await page.goto(route);
        if (who === 'president') await expect(page).toHaveURL(/\/dashboard$/);
        await settle(page, calls);
        out[`${who} ${route}`] = new URL(page.url()).pathname;
        // L250.3: the IT admin's two old addresses lead into the console.
        const moved = route === '/approvals' || route === '/backups' ? `/admin${route}` : route;
        expect(new URL(page.url()).pathname).toBe(who === 'president' ? '/dashboard' : moved);
      }
      await context.close();
    }
    fact('check8', out);
  });

  test('9. a report without giving keeps its ETag and answers 304', async ({ request }) => {
    const id = sql("select id from submissions where status='submitted' and deleted_at is null order by id desc limit 1")[0]![0];
    const first = await call(request, 'president', 'GET', `submissions/${id}`);
    const etag = first.headers.etag;
    const second = await call(request, 'president', 'GET', `submissions/${id}`, undefined, { 'If-None-Match': etag ?? '' });
    fact('check9', { id, first: first.status, etag: !!etag, cacheControl: first.headers['cache-control'], second: second.status });
    expect(etag).toBeTruthy();
    expect(second.status).toBe(304);
  });

  test('10. offline: Staff and My Reports never opened in the tab', async ({ browser, request }) => {
    const out: Record<string, any> = {};
    for (const target of ['Staff', 'My Reports']) {
      const { page, context, calls, errors } = await open(browser, request, 'president', '/dashboard', { height: 1000 });
      await expect(page.getByText('Whole conference').first()).toBeVisible();
      await settle(page, calls);
      await context.setOffline(true);
      await page.getByRole('link', { name: target }).or(page.getByRole('button', { name: target })).first().click();
      await page.waitForTimeout(15_000);
      const notices = await page.getByText('This page is not saved on this device yet', { exact: false }).count();
      out[target] = { url: new URL(page.url()).pathname, notices, text: (await page.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 400), errors: errors.slice(0, 4) };
      await shot(page, `c10-offline-${target.replace(' ', '-').toLowerCase()}`);
      await context.setOffline(false);
      await context.close();
    }
    fact('check10', out);
    for (const target of ['Staff', 'My Reports']) expect(out[target].notices, target).toBe(1);
  });

  test('11. regressions: youth, pastor, zone leader', async ({ browser, request }) => {
    const out: Record<string, any> = {};
    const screens = [
      { who: 'youth', route: '/dashboard', ready: /Youth Ministries Quarterly Report|Reports submitted/i },
      { who: 'youth', route: '/reports', ready: /\d+ \/ \d+ submitted/ },
      { who: 'pastor', route: '/dashboard', ready: /Membership|Reports submitted/i },
      { who: 'kmz', route: '/dashboard', ready: /Reports by district|Membership/i },
      { who: 'kmz', route: '/reports', ready: /Latest submissions/i },
    ];
    for (const s of screens) {
      const { page, context, calls, errors } = await open(browser, request, s.who, s.route, { height: 2400 });
      if (s.who === 'kmz' && s.route === '/reports') await page.getByRole('radio', { name: 'My zone' }).click();
      await expect(page.getByText(s.ready).first()).toBeVisible();
      await settle(page, calls);
      const name = `c11-${s.who}${s.route.replace('/', '-')}`;
      if (s.who === 'kmz' && s.route === '/reports') {
        // Open a filed district to show its church figures.
        await page.getByRole('button', { name: 'Expand Bunga Central' }).click();
        await settle(page, calls);
        await expect(page.getByText(/CUC-2026-Q4-BUNGACENTRAL-/).first()).toBeVisible();
        await expect(page.getByText('District total').first()).toBeVisible();
      }
      await shot(page, name);
      out[name] = { errors, calls: calls.length };
      await context.close();
    }
    fact('check11', out);
    for (const [k, v] of Object.entries(out)) expect((v as any).errors, k).toEqual([]);
  });

  test('shots at 1440 and 390, light and dark', async ({ browser, request }) => {
    test.setTimeout(3_600_000);
    const church = sql(`select name from churches where district_id=${districtId()} and deleted_at is null order by sort,name limit 1`)[0]![0]!;
    const roster = await get(request, 'president', `submissions/roster?unit=received&quarter=2026-Q4&zone=${zoneId()}`);
    const entry = entriesOf(roster).find((e: any) => e.form.key === 'church_monthly' && e.status === 'not_submitted' && e.can_waive);
    const made = await call(request, 'president', 'POST', 'waivers', { form_id: entry.form.id, period_id: entry.period.id, subject_type: entry.subject_type, subject_id: entry.subject_id, reason: 'P8 check: no report expected this month.' });
    expect([200, 201]).toContain(made.status);
    const waiver = made.body.waiver.id;
    const SHOTS: { name: string; who: string; route: string; ready: RegExp; act?: (p: Page) => Promise<void> }[] = [
      { name: 'home-conference', who: 'president', route: '/dashboard', ready: /Tithe received and remitted by zone/ },
      { name: 'home-church', who: 'president', route: '/dashboard', ready: /Tithe received and remitted by zone/, act: async (p) => { await choose(p, 'Zone', ZONE); await choose(p, 'District', DISTRICT); await choose(p, 'Church', church); await expect(p.getByText(`${DISTRICT} district`).first()).toBeVisible(); } },
      { name: 'reports-president', who: 'president', route: '/reports', ready: /\d+ \/ \d+ submitted/ },
      { name: 'reports-treasurer', who: 'treasurer', route: '/reports', ready: /\d+ \/ \d+ submitted/ },
      { name: 'reports-waived', who: 'president', route: '/reports', ready: /\d+ \/ \d+ submitted/, act: async (p) => { await choose(p, 'Zone', ZONE); await expect(p.getByText(/^Waived: P8 check/)).toBeVisible(); await p.getByText(/^Waived: P8 check/).scrollIntoViewIfNeeded(); } },
      { name: 'churches-district', who: 'president', route: `/churches?district=${districtId()}`, ready: /District pastor/ },
      { name: 'staff-filtered', who: 'president', route: '/staff', ready: /\d+ of \d+/, act: async (p) => { await choose(p, 'Zone', TREASURERS_ZONE); await choose(p, 'Role', /Treasurer$/i); } },
    ];
    const overflow: Record<string, number> = {};
    try {
      for (const s of SHOTS) for (const [width, height] of [[1440, 2000], [390, 3600]] as const) for (const scheme of ['light', 'dark'] as const) {
        const { page, context, calls } = await open(browser, request, s.who, s.route, { width, height, scheme });
        await expect(page.getByText(s.ready).first()).toBeVisible();
        await settle(page, calls, 2500);
        if (s.act) { await s.act(page); await settle(page, calls, 2500); }
        const over = await page.evaluate(() => Math.max(0, ...Array.from(document.querySelectorAll('*')).filter((e) => /auto|scroll/.test(getComputedStyle(e).overflowY) && e.clientWidth > 0).map((e) => e.scrollWidth - e.clientWidth)));
        if (over > 3) overflow[`${s.name}-${width}-${scheme}`] = over;
        await shot(page, `${s.name}-${width}-${scheme}`);
        await context.close();
      }
    } finally {
      expect((await call(request, 'president', 'DELETE', `waivers/${waiver}`)).status).toBeLessThan(300);
    }
    fact('shots.sidewaysOverflow', overflow);
  });
});
