/**
 * My Forms rules (L173), pure. The server decides which reports are listed (the due report is never
 * hidden) and sends `quarter_end`, `days_left` and `department`; this module only sorts them into the
 * filters and department cards.
 */
import { isSent } from '../../lib/reportTone';
import type { MyFormItem } from './types';

export const BASE_FILTERS = ['monthly', 'quarterly', 'biannual'] as const;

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
  return items.some((i) => i.quarter_end === true && !isSent(i.display_status));
}

/** The filter to open on: Monthly, unless it is empty and another filter holds the unsent work. */
export function defaultFilter(items: MyFormItem[]): string {
  if (items.some((i) => inFilter(i, 'monthly'))) return 'monthly';
  for (const f of filtersFor(items)) if (items.some((i) => inFilter(i, f))) return f;
  return 'monthly';
}

export type DepartmentGroup = {
  key: string;
  name: string | null;
  /** Forms still to send in this card. */
  toSend: number;
  items: MyFormItem[];
};

/** One card per department; officer forms (department null) go under "officers", shown last. */
export function departmentGroups(items: MyFormItem[]): DepartmentGroup[] {
  const map = new Map<string, DepartmentGroup>();
  for (const item of items) {
    const key = item.department?.key ?? 'officers';
    let g = map.get(key);
    if (!g) {
      g = { key, name: item.department?.name ?? null, toSend: 0, items: [] };
      map.set(key, g);
    }
    g.items.push(item);
    if (!isSent(item.display_status)) g.toSend += 1;
  }
  const list = [...map.values()];
  // Unsent work first inside a card: the soonest due date on top.
  for (const g of list) {
    g.items.sort((a, b) => Number(isSent(a.display_status)) - Number(isSent(b.display_status))
      || (a.days_left ?? 9999) - (b.days_left ?? 9999));
  }
  return list.sort((a, b) => (a.key === 'officers' ? 1 : 0) - (b.key === 'officers' ? 1 : 0)
    || b.toSend - a.toSend || (a.name ?? '').localeCompare(b.name ?? ''));
}

/** Reminders list for Home (L172): every unsent report, soonest first. */
export function reminders(items: MyFormItem[]): MyFormItem[] {
  return items
    .filter((i) => !isSent(i.display_status))
    .sort((a, b) => (a.days_left ?? 9999) - (b.days_left ?? 9999) || a.period.due_on.localeCompare(b.period.due_on));
}

/** English ordinals live in i18n (L181): this gives the key for the nth reminder. */
export function ordinalKey(index: number): string {
  return index >= 0 && index <= 4 ? `forms.ordinal_${index}` : 'forms.ordinal_n';
}
