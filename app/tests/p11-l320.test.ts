import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.hoisted(() => {
  const data = new Map<string, string>();
  (globalThis as { localStorage?: unknown }).localStorage = {
    getItem: (k: string) => data.get(k) ?? null,
    setItem: (k: string, v: string) => void data.set(k, v),
    removeItem: (k: string) => void data.delete(k),
    key: (i: number) => [...data.keys()][i] ?? null,
    get length() { return data.size; },
  };
});

const server = vi.hoisted(() => ({ answer: {} as unknown }));
vi.mock('@tanstack/react-query', async (actual) => ({ ...(await actual<typeof import('@tanstack/react-query')>()), useQuery: (options: unknown) => options }));
vi.mock('../src/lib/api', () => ({ API_BASE: '', ApiError: class extends Error {}, tokenRefused: () => undefined, api: async () => server.answer }));
vi.mock('../src/lib/storage', () => ({ getToken: async () => 't' }));

import { useSubmission } from '../src/features/forms/api';
import { summaryOf } from '../src/features/forms/churchStatus';
import { attentionOrder, departmentGroups, quarterEndPending, reminders } from '../src/features/forms/myFormsModel';
import type { MyFormItem } from '../src/features/forms/types';
import { assignmentClose, currentWeek } from '../src/features/treasury/live/model';
import { refusalText, waitingReports } from '../src/features/treasury/refusals';
import { cacheGet, cacheKeys } from '../src/offline/cache';
import { noteStarted, sweepCopies } from '../src/offline/copies';
import { upgradeSubmission } from '../src/features/forms/upgradeSubmission';
import { asAnswers } from '../src/features/forms/answers';
import { recalculate } from '../src/features/forms/calc';
import { loadUser } from '../src/lib/meSession';
import { setOwner, userKey } from '../src/offline/owner';
import { storage } from '../src/offline/storage';

const report = (status: string, giving = true) => ({ submission: { status, definition: { sections: [{ key: 'book', ...(giving ? { personal_data: 'giving' } : {}) }] } } });
const listed = (id: number, display_status: string) => ({ data: [{ submission_id: id, display_status }] });
const read = async (id: number, answer: unknown) => {
  server.answer = answer;
  await (useSubmission(id) as unknown as { queryFn: () => Promise<unknown> }).queryFn();
  await new Promise((done) => setTimeout(done, 0));
  return cacheGet(cacheKeys.submission(id));
};

beforeEach(async () => {
  for (const key of await storage.keys()) await storage.remove(key);
  setOwner(1);
});

describe('L320.1: giving by name stays off the device except for the person filling it', () => {
  it('does not store a sent weekly report opened from the report page, and drops an earlier copy', async () => {
    await storage.set(userKey(1, 'sub:5'), report('draft'));
    expect(await read(5, report('submitted'))).toBeNull();
  });

  it('stores the person\'s own draft, and a returned report that is theirs to send', async () => {
    expect(await read(5, report('draft'))).toBeTruthy();
    await storage.set(userKey(1, 'my-forms'), listed(6, 'returned'));
    expect(await read(6, report('returned'))).toBeTruthy();
    expect(await read(7, report('returned'))).toBeNull();
  });

  it('does not store a draft of an audited period: nobody fills it (L322.2)', async () => {
    expect(await read(9, { submission: { ...report('draft').submission, closed: 'period_audited' } })).toBeNull();
  });

  it('stores a report with no giving section as before', async () => {
    expect(await read(8, report('submitted', false))).toBeTruthy();
  });

  it('keeps a draft only while My Forms lists it as unsent, once there is a My Forms copy (L323, N1)', async () => {
    await storage.set(userKey(1, 'my-forms'), listed(3, 'draft'));
    expect(await read(3, report('draft'))).toBeTruthy();
    expect(await read(4, report('draft'))).toBeNull();
    await storage.set(userKey(1, 'my-forms'), { data: [{ form: { key: 'church_weekly' }, period: { id: 72 }, submission_id: null, display_status: 'not_started' }] });
    await noteStarted(1, 'church_weekly', 72, 19);
    expect(await read(19, report('draft'))).toBeTruthy();
    const item = (id: number) => ({ form: { key: 'church_weekly' }, period: { id: 72 }, subject: { type: 'church', id }, submission_id: null, display_status: 'not_started' });
    await storage.set(userKey(1, 'my-forms'), { data: [item(5), item(6)] });
    await noteStarted(1, 'church_weekly', 72, 20, { type: 'church', church: { id: 6, name: 'B' } });
    const kept = await storage.get<{ data: { submission_id: number | null }[] }>(userKey(1, 'my-forms'));
    expect(kept!.data.map((i) => i.submission_id)).toEqual([null, 20]);
  });

  it('sweeps at a start with no token and after a 401 (L323, N2)', async () => {
    const tokens = (token: string | null) => ({ getToken: async () => token, clearToken: async () => undefined });
    const refused = async () => { throw Object.assign(new Error('401'), { status: 401 }); };
    for (const [token, fetchMe] of [[null, refused], ['t', refused]] as const) {
      await storage.set(userKey(1, 'sub:1'), report('submitted'));
      await loadUser({ ...tokens(token), fetchMe });
      expect(await storage.get(userKey(1, 'sub:1'))).toBeNull();
    }
  });

  it('sweeps old copies that break the rule, and keeps a queued report until it is sent', async () => {
    await storage.set(userKey(1, 'sub:1'), report('submitted'));
    await storage.set(userKey(2, 'sub:2'), report('returned'));
    await storage.set(userKey(1, 'sub:3'), report('draft'));
    await storage.set(userKey(1, 'my-forms'), { data: [{ submission_id: 3, display_status: 'submitted' }, { submission_id: 5, display_status: 'draft' }] });
    await storage.set(userKey(1, 'sub:4'), report('submitted'));
    await storage.set(userKey(1, 'queue:4'), [{ paths: [] }]);
    await storage.set(userKey(1, 'sub:5'), report('draft'));
    await storage.set(userKey(1, 'sub:6'), report('submitted', false));
    await sweepCopies();
    expect((await storage.keys()).filter((k) => k.includes(':sub:')).sort()).toEqual(['offline:u1:sub:4', 'offline:u1:sub:5', 'offline:u1:sub:6']);
  });
});

const item = (id: number, extra: Partial<MyFormItem> = {}): MyFormItem => ({
  form: { key: 'church_weekly', title: 'W', cycle: 'weekly' }, period: { id, label: 'W', due_on: '2026-12-20', ends_on: '2026-12-19' },
  submission_id: id, display_status: 'overdue', completeness_pct: 10, days_left: -9, quarter_end: true, ...extra,
});

describe('L319', () => {
  it('counts a closed draft in no reminder or owed figure, and still lists it', () => {
    const closed = item(1, { closed: 'period_audited' });
    expect(reminders([closed])).toEqual([]);
    expect(attentionOrder([closed])).toEqual([]);
    expect(quarterEndPending([closed])).toBe(false);
    const [group] = departmentGroups([closed]);
    expect(group.toSend).toBe(0);
    expect(group.items).toEqual([closed]);
    expect(currentWeek([closed], '2026-12-29')).toBeUndefined();
  });

  it('counts a church row filled from weekly reports as filled', () => {
    expect(summaryOf(['not_started', 'started', 'filled', 'not_started'], [true, true, false, false])).toEqual({ filled: 3, started: 0, total: 4 });
  });

  it('cancels an assignment not started or a pending one of my own, and ends a running one', () => {
    const a = (status: string, starts_on: string, ends_on: string | null = null) => ({ status, starts_on, ends_on });
    expect(assignmentClose(a('confirmed', '2027-01-01'), '2026-12-29', false)).toBe('cancel');
    expect(assignmentClose(a('confirmed', '2026-12-29'), '2026-12-29', false)).toBe('end');
    expect(assignmentClose(a('confirmed', '2026-01-01', '2026-02-01'), '2026-12-29', false)).toBeNull();
    expect(assignmentClose(a('pending', '2026-01-01'), '2026-12-29', true)).toBe('cancel');
    // L323 (N3): not begun, anyone who manages assignments may cancel it, pending too.
    expect(assignmentClose(a('pending', '2027-01-01'), '2026-12-29', false)).toBe('cancel');
    expect(assignmentClose(a('pending', '2026-01-01'), '2026-12-29', false)).toBeNull();
    expect(assignmentClose(a('lapsed', '2027-01-01'), '2026-12-29', true)).toBeNull();
    expect(assignmentClose(a('cancelled', '2027-01-01'), '2026-12-29', true)).toBeNull();
  });

  it('names the reports a mark waits for, and words an audit with no name', () => {
    expect(waitingReports({ code: 'weeks_open', details: { submission_ids: [3, 4] } })).toEqual([3, 4]);
    expect(refusalText({ code: 'period_audited', details: { by: null } }, (key) => key)).toBe('p11.refused.period_audited_unnamed');
  });
});

describe('L323 (N4): the live count reads giver cells as the server does', () => {
  it('reads masked, anonymised and loose giver cells as blank', () => {
    const rows = [{ giver: { giver_id: 4, name: 'A' } }, { giver: { loose: true } }, { giver: { masked: true } }, { giver: { anonymised: true } }];
    const sections = [
      { key: 'book', layout: 'repeating_table', columns: [{ key: 'giver' }] },
      { key: 'sums', layout: 'fields', fields: [{ key: 'named', calc: 'count($book.giver)' }] },
    ] as never;
    const answers: Record<string, Record<string, unknown> | unknown[]> = { book: rows, sums: {} };
    recalculate(sections, answers as never);
    expect(answers.sums).toEqual({ named: 1 });
  });
});

describe('a repeating table with totals is read as its rows', () => {
  it('turns the server\'s object into the list, and leaves other sections alone', () => {
    const church = { church_1: { a: 1 }, _totals: { a: 1 } };
    const definition = { sections: ['cash_book', 'empty'].map((key) => ({ key, layout: 'repeating_table' })) } as never;
    const read = asAnswers({ cash_book: { '1': { a: 2 }, '0': { a: 1 }, _totals: { a: 3 } }, empty: { _totals: {} }, church, head: { book_no: 'B' } }, definition);
    expect(read).toEqual({ cash_book: [{ a: 1 }, { a: 2 }], empty: [], church, head: { book_no: 'B' } });
  });

  it('keeps every row of a form that is not treasury\'s, stored as an object and saved back as a list (L324)', () => {
    // digital_media_q's `media` table has column totals, so the server answers it as an object.
    const stored = { media: { '0': { platform: 'Radio', yt_reach: 10 }, '1': { platform: 'TV', yt_reach: 20 }, _totals: { yt_reach: 30 } } };
    const read = upgradeSubmission({ answers: stored, definition: { sections: [{ key: 'media', layout: 'repeating_table' }] } } as never).answers!;
    const rows = read.media as Record<string, unknown>[];
    const saved = JSON.parse(JSON.stringify({ answers: { ...read, media: [...rows, { platform: 'Web', yt_reach: 5 }] } })).answers;
    expect(saved.media).toEqual([stored.media['0'], stored.media['1'], { platform: 'Web', yt_reach: 5 }]);
  });

  it('keeps a matrix with digit row keys keyed by row (L327.1)', () => {
    const matrix = { '1': { a: 1 }, '2': { a: 2 }, '3': { a: 3 }, _totals: { a: 6 } };
    const definition = { sections: [{ key: 'grid', layout: 'matrix' }] } as never;
    expect(asAnswers({ grid: matrix }, definition).grid).toBe(matrix);
  });

  it('orders row 10 after row 2 (L327.3)', () => {
    const definition = { sections: [{ key: 'book', layout: 'repeating_table' }] } as never;
    const read = asAnswers({ book: { '10': { a: 10 }, '2': { a: 2 }, _totals: {} } }, definition);
    expect(read.book).toEqual([{ a: 2 }, { a: 10 }]);
  });

  it('keeps null answers null (L327.3)', () => {
    expect(upgradeSubmission({ answers: null } as never).answers).toBeNull();
  });
});

describe('a one-name reference never reads a table (L325)', () => {
  it('reads a blank field as blank when a table has the same name, as the server does', () => {
    const sections = [
      { key: 'sums', layout: 'table', rows: [{ key: 'grand_total', calc: '$cash + $cheques_total', blank_as_zero: true }] },
      { key: 'cash', layout: 'repeating_table', columns: [{ key: 'amount' }] },
    ] as never;
    const answers: Record<string, unknown> = { sums: { cheques_total: 5 }, cash: [] };
    recalculate(sections, answers as never);
    expect(answers.sums).toEqual({ cheques_total: 5, grand_total: 5 });
  });
});
