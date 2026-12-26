/**
 * Month strip rules (L176), pure. A report sits under the month its period ends: a quarter under its
 * last month, a half-year under June or December, a year under December.
 */
export type PeriodLike = { label: string; ends_on?: string | null };

const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

/** The year and month (1-12) a period ends in, or null when it cannot be told. `ends_on` wins over the label. */
export function periodEnd(period: PeriodLike | null | undefined): { year: number; month: number } | null {
  if (!period) return null;
  if (period.ends_on && /^\d{4}-\d{2}/.test(period.ends_on)) {
    return { year: Number(period.ends_on.slice(0, 4)), month: Number(period.ends_on.slice(5, 7)) };
  }
  const label = period.label.trim();
  const year = /(\d{4})/.exec(label)?.[1];
  if (!year) return null;
  const y = Number(year);
  const q = /^Q([1-4])\b/i.exec(label);
  if (q) return { year: y, month: Number(q[1]) * 3 };
  const h = /^H([12])\b/i.exec(label);
  if (h) return { year: y, month: Number(h[1]) * 6 };
  const m = MONTHS.findIndex((name) => label.toLowerCase().startsWith(name) || label.toLowerCase().startsWith(name.slice(0, 3)));
  if (m !== -1) return { year: y, month: m + 1 };
  // A bare year is an annual report.
  if (/^\d{4}$/.test(label)) return { year: y, month: 12 };
  return null;
}

/** "YYYY-MM" for the `month=` filter. */
export function monthParam(year: number, month: number): string {
  return `${year}-${String(month).padStart(2, '0')}`;
}

export function currentMonth(now: Date = new Date()): { year: number; month: number } {
  return { year: now.getFullYear(), month: now.getMonth() + 1 };
}

export type StripMonth = { month: number; param: string; count: number; empty: boolean };

/** The twelve months of a year, each with the number of reports ending in it. */
export function stripFor<T extends { period: PeriodLike | null }>(year: number, reports: T[]): StripMonth[] {
  const counts = new Array<number>(12).fill(0);
  for (const r of reports) {
    const end = periodEnd(r.period);
    if (end && end.year === year) counts[end.month - 1] += 1;
  }
  return counts.map((count, i) => ({ month: i + 1, param: monthParam(year, i + 1), count, empty: count === 0 }));
}

/** The reports under one month of one year. */
export function reportsInMonth<T extends { period: PeriodLike | null }>(year: number, month: number, reports: T[]): T[] {
  return reports.filter((r) => {
    const end = periodEnd(r.period);
    return end != null && end.year === year && end.month === month;
  });
}

/** Years offered by the year chip: this year and the two before, plus any year a report is in. */
export function yearChoices<T extends { period: PeriodLike | null }>(nowYear: number, reports: T[]): number[] {
  const set = new Set<number>([nowYear, nowYear - 1, nowYear - 2]);
  for (const r of reports) {
    const end = periodEnd(r.period);
    if (end) set.add(end.year);
  }
  return [...set].sort((a, b) => b - a);
}

/** Switching the year keeps the month, so the reader stays in the same place of the calendar. */
export function switchYear(sel: { year: number; month: number }, year: number): { year: number; month: number } {
  return { year, month: sel.month };
}

export type DepartmentReports<T> = { key: string; name: string | null; items: T[] };

/** Group by department; reports without a department are the officers' own, shown last. */
export function groupByDepartment<T extends { department: { key?: string; name: string } | null }>(reports: T[]): DepartmentReports<T>[] {
  const map = new Map<string, DepartmentReports<T>>();
  for (const r of reports) {
    const key = r.department?.key ?? r.department?.name ?? 'officers';
    const g = map.get(key) ?? { key, name: r.department?.name ?? null, items: [] };
    g.items.push(r);
    map.set(key, g);
  }
  return [...map.values()].sort((a, b) => (a.key === 'officers' ? 1 : 0) - (b.key === 'officers' ? 1 : 0) || (a.name ?? '').localeCompare(b.name ?? ''));
}

/** Edit-window state of one report row (L176). */
export type EditState =
  | { kind: 'edit'; msLeft: number }
  | { kind: 'requested'; at: string }
  | { kind: 'ask' }
  | { kind: 'read_only' };

export function editState(row: {
  edit_window_ends_at?: string | null;
  can?: { edit?: boolean; request_edit?: boolean };
  edit_request?: { status: string; requested_at: string } | null;
}, now: number = Date.now()): EditState {
  const end = row.edit_window_ends_at ? new Date(row.edit_window_ends_at).getTime() : null;
  if (row.can?.edit && end != null && end > now) return { kind: 'edit', msLeft: end - now };
  if (row.edit_request && row.edit_request.status === 'pending') return { kind: 'requested', at: row.edit_request.requested_at };
  if (row.can?.request_edit) return { kind: 'ask' };
  return { kind: 'read_only' };
}

/** "2 d 4 h" / "3 h 10 min" / "12 min" for the time left; the caller supplies unit words. */
export function timeLeft(ms: number): { days: number; hours: number; minutes: number } {
  const total = Math.max(0, Math.floor(ms / 60_000));
  return { days: Math.floor(total / 1440), hours: Math.floor((total % 1440) / 60), minutes: total % 60 };
}
