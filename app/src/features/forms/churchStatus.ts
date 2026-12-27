/**
 * Church by church (L174), pure. A church row counts as filled when every required cell holds a value
 * (0 is a value); started when any cell holds one; otherwise not started. The server derives the same
 * row status on save, so a church that shows "filled" here is filled there.
 */
import type { FieldDef } from './types';

export type ChurchStatus = 'not_started' | 'started' | 'filled';

const has = (v: unknown): boolean => v !== undefined && v !== null && v !== '' && !(Array.isArray(v) && v.length === 0);

/** The cells a person fills: not calculated and not read only. */
function inputs(columns: FieldDef[]): FieldDef[] {
  return columns.filter((c) => !c.calc && !c.read_only && !c.carry_forward);
}

export function churchStatus(row: Record<string, unknown> | undefined | null, columns: FieldDef[]): ChurchStatus {
  const cells = inputs(columns);
  const required = cells.filter((c) => c.required);
  // A table with no required cell: every input cell is expected.
  const expected = required.length > 0 ? required : cells;
  const filled = expected.length > 0 && expected.every((c) => has(row?.[c.key]));
  if (filled) return 'filled';
  return cells.some((c) => has(row?.[c.key])) ? 'started' : 'not_started';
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

/** The next church still to fill after `current`, wrapping once; null when every church is filled. */
export function nextToFill(keys: string[], statuses: Record<string, ChurchStatus>, current: string | null): string | null {
  if (keys.length === 0) return null;
  const start = current ? keys.indexOf(current) : -1;
  for (let i = 1; i <= keys.length; i += 1) {
    const k = keys[(start + i) % keys.length];
    if (statuses[k] !== 'filled' && k !== current) return k;
  }
  return null;
}
