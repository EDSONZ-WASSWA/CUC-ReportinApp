/**
 * Church by church (L174, L186), pure. One rule, the server's: the cells that count are the required cells that are
 * not calculated (read-only and carried-forward cells count, as in completeness). Filled when every one holds a value (0 is a
 * value); started when any holds one; otherwise not started. With no required cell the row is filled once any
 * writable cell has a value. After a save the app shows the server's `church_rows`; this rule is for unsaved typing.
 */
import type { FieldDef } from './types';
import { isVisible } from './visibility';

export type ChurchStatus = 'not_started' | 'started' | 'filled' | 'needs_correction';

const has = (v: unknown): boolean => v !== undefined && v !== null && v !== '' && !(Array.isArray(v) && v.length === 0);

// The columns completeness counts: not calculated; read-only columns are included because completeness counts them (L193.11).
const writable = (columns: FieldDef[], row: Record<string, unknown> | undefined | null): FieldDef[] =>
  columns.filter((c) => !c.calc && isVisible(c.visible_if, row ?? {}));

export function churchStatus(row: Record<string, unknown> | undefined | null, columns: FieldDef[]): ChurchStatus {
  const cells = writable(columns, row);
  const required = cells.filter((c) => c.required);
  // No required column: the row is filled once a cell the filler can type in has a value.
  if (required.length === 0) return cells.some((c) => !c.read_only && has(row?.[c.key])) ? 'filled' : 'not_started';
  const count = required.filter((c) => has(row?.[c.key])).length;
  if (count === required.length) return 'filled';
  return count > 0 ? 'started' : 'not_started';
}

export function churchSummary(rows: Record<string, unknown>[], columns: FieldDef[]): { filled: number; started: number; total: number } {
  let filled = 0;
  let started = 0;
  for (const r of rows) {
    const s = churchStatus(r, columns);
    if (s === 'filled') filled += 1;
    else if (s === 'started') started += 1;
  }
  return { filled, started, total: rows.length };
}

/** One entry of the server's `church_rows` (API_CONTRACT Phase 6, L186). */
export type ChurchRowStatus = {
  church_id: number; name: string; status: 'not_started' | 'in_progress' | 'filled' | 'needs_correction';
  /** L316.3.1: set when any of the church's figures come from its weekly reports. */
  weekly?: { weeks_final: number; weeks_expected: number } | null;
};

/**
 * The status shown for one church row (L186): the server's after a save, the local rule only while the row
 * holds typing the server has not seen (`dirty`), or when the server sent nothing for it.
 */
export function shownStatus(
  row: Record<string, unknown> | undefined | null,
  columns: FieldDef[],
  rowKey: string,
  server: ChurchRowStatus[] | undefined,
  dirty: boolean,
): ChurchStatus {
  const id = /^church_(\d+)$/.exec(rowKey)?.[1];
  const hit = !dirty && id ? server?.find((r) => String(r.church_id) === id) : undefined;
  if (hit) return hit.status === 'in_progress' ? 'started' : hit.status;
  return churchStatus(row, columns);
}

/** `weekly` marks, row by row, those filled from the weekly reports: they count as filled (L319.8). */
export function summaryOf(statuses: ChurchStatus[], weekly: boolean[] = []): { filled: number; started: number; total: number } {
  return {
    filled: statuses.filter((s, i) => s === 'filled' || weekly[i]).length,
    started: statuses.filter((s, i) => s === 'started' && !weekly[i]).length,
    total: statuses.length,
  };
}

/** The Sabbaths behind a church row's figures from its weekly reports, or null. A row to correct says that first. */
export function weeklyFigures(rowKey: string, status: ChurchStatus, server: ChurchRowStatus[] | undefined): { confirmed: number; expected: number } | null {
  const id = /^church_(\d+)$/.exec(rowKey)?.[1];
  const weekly = status === 'needs_correction' ? null : server?.find((r) => String(r.church_id) === id)?.weekly;
  return weekly ? { confirmed: weekly.weeks_final, expected: weekly.weeks_expected } : null;
}

/** Whether any church row's figures come from weekly reports: only then does the list lead to their analysis (L316.5). */
export const hasWeeklyRow = (server: ChurchRowStatus[] | undefined): boolean => !!server?.some((r) => r.weekly);
