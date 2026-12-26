/**
 * Church by church (L174, L186), pure. One rule, the server's: the cells that count are the required cells that are
 * not calculated and not read only (a carried-forward cell counts). Filled when every one holds a value (0 is a
 * value); started when any holds one; otherwise not started. With no required cell the row is filled once any
 * writable cell has a value. After a save the app shows the server's `church_rows`; this rule is for unsaved typing.
 */
import type { FieldDef } from './types';

export type ChurchStatus = 'not_started' | 'started' | 'filled';

const has = (v: unknown): boolean => v !== undefined && v !== null && v !== '' && !(Array.isArray(v) && v.length === 0);

const writable = (columns: FieldDef[]): FieldDef[] => columns.filter((c) => !c.calc && !c.read_only);

export function churchStatus(row: Record<string, unknown> | undefined | null, columns: FieldDef[]): ChurchStatus {
  const cells = writable(columns);
  const required = cells.filter((c) => c.required);
  if (required.length === 0) return cells.some((c) => has(row?.[c.key])) ? 'filled' : 'not_started';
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
