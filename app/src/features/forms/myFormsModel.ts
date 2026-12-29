/**
 * My Forms rules (L173), pure. The server decides which reports are listed (the due report is never
 * hidden) and sends `quarter_end`, `days_left` and `department`; this module only sorts them into the
 * filters and department cards.
 */
import type { QueueStates } from '../../offline/queue';
import { isSent, reportTone, type ReportTone } from '../../lib/reportTone';
import type { MyFormItem } from './types';

export const BASE_FILTERS = ['monthly', 'quarterly', 'biannual'] as const;

/** Still to be sent. A draft of an audited period is closed (L319.2): listed, but nothing is owed for it. */
export const isOwed = (i: MyFormItem): boolean => !isSent(i.display_status) && !i.closed;

/** The filters shown: the three fixed ones, plus one for any other cycle the user has a form in. */
export function filtersFor(items: MyFormItem[]): string[] {
  const out: string[] = [...BASE_FILTERS];
  for (const i of items) {
    const c = i.form.cycle ?? 'other';
    if (!out.includes(c)) out.push(c);
  }
  return out;
}

/** True when the item belongs under the filter. Monthly forms that close a quarter also sit under Quarterly. */
export function inFilter(item: MyFormItem, filter: string): boolean {
  const cycle = item.form.cycle ?? 'other';
  if (cycle === filter) return true;
  return filter === 'quarterly' && cycle === 'monthly' && item.quarter_end === true;
}

/** The dot on the Quarterly filter: a quarter-end report is not yet sent. */
export function quarterEndPending(items: MyFormItem[]): boolean {
  return items.some((i) => i.quarter_end === true && isOwed(i));
}

/** The filter to open on: the one holding the most urgent unsent report; else Monthly, else the first with anything. */
export function defaultFilter(items: MyFormItem[]): string {
  const filters = filtersFor(items);
  const unsent = items.filter(isOwed)
    .sort((a, b) => (a.days_left ?? 9999) - (b.days_left ?? 9999));
  for (const item of unsent) {
    // A monthly form that closes a quarter sits under both; Monthly wins the tie.
    const f = filters.find((x) => inFilter(item, x));
    if (f) return f;
  }
  if (items.some((i) => inFilter(i, 'monthly'))) return 'monthly';
  for (const f of filters) if (items.some((i) => inFilter(i, f))) return f;
  return 'monthly';
}

/**
 * My Forms follows the view (L185). District view: district and church reports. Zone view: zone reports only.
 * Department view (L198): the district list, as a director who also pastors still owes it. Station: none. An item without `subject.type` (an older server) counts as a district report.
 */
export function itemsForView(items: MyFormItem[], view: { station: boolean; scope: 'district' | 'zone' | 'department' }): MyFormItem[] {
  if (view.station) return [];
  const type = (i: MyFormItem) => i.subject?.type ?? 'district';
  return items.filter((i) => (view.scope === 'zone' ? type(i) === 'zone' : type(i) !== 'zone'));
}

export type DepartmentGroup = {
  key: string;
  name: string | null;
  /** Forms still to send in this card. */
  toSend: number;
  /** The most urgent tone among the unsent forms (L173), or sent when all are. */
  tone: ReportTone;
  items: MyFormItem[];
};

/** One card per department; officer forms (department null) go under "officers", shown last. */
export function departmentGroups(items: MyFormItem[]): DepartmentGroup[] {
  const map = new Map<string, DepartmentGroup>();
  for (const item of items) {
    const key = item.department?.key ?? 'officers';
    let g = map.get(key);
    if (!g) {
      g = { key, name: item.department?.name ?? null, toSend: 0, tone: 'sent', items: [] };
      map.set(key, g);
    }
    g.items.push(item);
    if (isOwed(item)) {
      g.toSend += 1;
      const tone = reportTone({ sent: false, daysLeft: item.days_left });
      if (g.tone === 'sent' || (tone === 'urgent')) g.tone = tone;
    }
  }
  const list = [...map.values()];
  // Unsent work first inside a card: the soonest due date on top.
  for (const g of list) {
    g.items = [...attentionOrder(g.items), ...g.items.filter((i) => !isOwed(i))];
  }
  return list.sort((a, b) => (a.key === 'officers' ? 1 : 0) - (b.key === 'officers' ? 1 : 0)
    || b.toSend - a.toSend || (a.name ?? '').localeCompare(b.name ?? ''));
}

/**
 * The order to work through unsent reports (L194.8): the one due now (soonest, not yet overdue) first, then the
 * overdue ones, the oldest first, then the rest by date. One form can appear for several periods, so the key of an
 * item is its form and period, never the form alone.
 */
export function attentionOrder(items: MyFormItem[]): MyFormItem[] {
  const d = (i: MyFormItem) => i.days_left ?? 9999;
  const unsent = items.filter(isOwed);
  const current = unsent.filter((i) => d(i) >= 0).sort((a, b) => d(a) - d(b) || a.period.due_on.localeCompare(b.period.due_on));
  const overdue = unsent.filter((i) => d(i) < 0).sort((a, b) => d(a) - d(b) || a.period.due_on.localeCompare(b.period.due_on));
  return [...current.slice(0, 1), ...overdue, ...current.slice(1)];
}

export const itemKey = (i: MyFormItem): string => `${i.form.key}-${i.period.id}-${i.subject?.type ?? 'district'}-${i.subject?.id ?? 0}`;

/** Reminders list for Home (L172): every unsent report, soonest first. */
export function reminders(items: MyFormItem[]): MyFormItem[] {
  return items
    .filter(isOwed)
    .sort((a, b) => (a.days_left ?? 9999) - (b.days_left ?? 9999) || a.period.due_on.localeCompare(b.period.due_on));
}

/** L201: how many reminders Home shows before "See all (N)". */
export const HOME_REMINDERS = 5;

/** L207.3: the tab My Forms opens on when a refused report sits outside the usual one; undefined with none. */
export function refusedFilter(items: MyFormItem[], filters: string[], states: QueueStates): string | undefined {
  const refused = items.find((i) => i.submission_id !== null && states[i.submission_id] === 'refused');
  return refused ? filters.find((f) => inFilter(refused, f)) : undefined;
}

/** Home's capped reminders: overdue first (oldest first), then due soonest; `total` counts them all. */
export function topReminders(items: MyFormItem[], limit = HOME_REMINDERS, states: QueueStates = {}): { shown: MyFormItem[]; total: number; more: boolean } {
  const stateOf = (i: MyFormItem) => (i.submission_id === null ? undefined : states[i.submission_id]);
  // L207.3: a refused report comes first, sent or not, so the cap never hides it; a sent one with a queue is listed too.
  const due = reminders(items);
  const all = [...due, ...items.filter((i) => stateOf(i) && !due.includes(i))]
    .sort((a, b) => Number(stateOf(b) === 'refused') - Number(stateOf(a) === 'refused'));
  return { shown: all.slice(0, limit), total: all.length, more: all.length > limit };
}

/** English ordinals live in i18n (L181): this gives the key for the nth reminder. */
export function ordinalKey(index: number): string {
  return index >= 0 && index <= 4 ? `forms.ordinal_${index}` : 'forms.ordinal_n';
}
