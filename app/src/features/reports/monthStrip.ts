/**
 * Month strip rules (L176), pure. A report sits under the month its period ends: a quarter under its
 * last month, a half-year under June or December, a year under December.
 */
export type PeriodLike = { label?: string; ends_on?: string | null };

/** The year and month (1-12) a period ends in, from the server's `period.ends_on`. The app never parses a label (L183). */
export function periodEnd(period: PeriodLike | null | undefined): { year: number; month: number } | null {
  const e = period?.ends_on;
  if (!e || !/^\d{4}-\d{2}/.test(e)) return null;
  return { year: Number(e.slice(0, 4)), month: Number(e.slice(5, 7)) };
}

/** "YYYY-MM" for the `month=` filter. */
export function monthParam(year: number, month: number): string {
  return `${year}-${String(month).padStart(2, '0')}`;
}

export type StripMonth = { month: number; param: string; count: number; empty: boolean };

/** The twelve months of a year, each with the server's count (`meta.months`, keys "1".."12") of reports ending in it. */
export function stripFromMonths(year: number, months: Record<string, number> | undefined | null): StripMonth[] {
  return Array.from({ length: 12 }, (_, i) => {
    const count = Number(months?.[String(i + 1)] ?? months?.[String(i + 1).padStart(2, '0')] ?? 0) || 0;
    return { month: i + 1, param: monthParam(year, i + 1), count, empty: count === 0 };
  });
}

/** Years offered by the year chip: this year and the four before. */
export function yearChoices(nowYear: number): number[] {
  return Array.from({ length: 5 }, (_, i) => nowYear - i);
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

/** Edit-window state of one report row (L176, L184). `can.edit` is the truth; the time left runs to the later of the window and a grant. */
export type EditState =
  | { kind: 'edit'; msLeft: number | null }
  | { kind: 'requested'; at: string }
  | { kind: 'ask' }
  | { kind: 'read_only' };

export function editState(row: {
  edit_window_ends_at?: string | null;
  can?: { edit?: boolean; request_edit?: boolean };
  edit_request?: { status: string; requested_at: string; grant_ends_at?: string | null } | null;
}, now: number = Date.now()): EditState {
  if (row.can?.edit) {
    const ends = [row.edit_window_ends_at, row.edit_request?.status === 'granted' ? row.edit_request.grant_ends_at : null]
      .map((v) => (v ? new Date(v).getTime() : NaN))
      .filter((t) => !Number.isNaN(t));
    const latest = ends.length ? Math.max(...ends) : null;
    return { kind: 'edit', msLeft: latest != null && latest > now ? latest - now : null };
  }
  if (row.edit_request?.status === 'pending') return { kind: 'requested', at: row.edit_request.requested_at };
  if (row.can?.request_edit) return { kind: 'ask' };
  return { kind: 'read_only' };
}

/** "2 d 4 h" / "3 h 10 min" / "12 min" for the time left; the caller supplies unit words. */
export function timeLeft(ms: number): { days: number; hours: number; minutes: number } {
  const total = Math.max(0, Math.floor(ms / 60_000));
  return { days: Math.floor(total / 1440), hours: Math.floor((total % 1440) / 60), minutes: total % 60 };
}
