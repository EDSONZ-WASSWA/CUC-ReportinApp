/**
 * L334: what stays to be sent once a save, a poll or a refused save has answered. The app goes by facts, never by
 * comparing its values with the server's: what was sent, what changed on the screen since, and which rows the server
 * says it dropped.
 */
import { mergeRemoteAnswers } from '../../offline/merge';
import { editedPaths, isCalculatedPath } from './calculatedPaths';
import { readPath, removePath, writePath } from './paths';
import type { Answers, SectionDef } from './types';

/** `dropped_rows` of a save's answer: by table (`section`, or `section.block.table`), the row numbers it dropped. */
export type DroppedRows = Record<string, number[]>;

const clone = <T>(v: T): T => (v === undefined ? v : (JSON.parse(JSON.stringify(v)) as T));

const rowsAt = (answers: Answers, table: string): unknown[] | null => {
  const value = readPath(answers, table).value;
  return Array.isArray(value) ? value : null;
};

/** The repeating tables of these answers, those inside blocks included. */
function tablesIn(sections: SectionDef[] | undefined, answers: Answers): string[] {
  return (sections ?? []).flatMap((s) => {
    if (s.layout === 'repeating_table') return [s.key];
    if (s.layout !== 'blocks') return [];
    const inner = (s.block_sections ?? []).filter((t) => t.layout === 'repeating_table');
    const blocks = Object.keys((answers[s.key] ?? {}) as object).filter((b) => b !== '_meta' && b !== '_totals');
    return blocks.flatMap((b) => inner.map((t) => `${s.key}.${b}.${t.key}`));
  });
}

/** The row a path lies in, when it lies in this table. */
function rowOf(path: string, table: string): { index: number; rest: string } | null {
  if (!path.startsWith(`${table}.`)) return null;
  const [index, ...rest] = path.slice(table.length + 1).split('.');
  return { index: Number(index), rest: rest.map((r) => `.${r}`).join('') };
}

/** A value as it is compared: without calculated and missing cells. */
function typed(sections: SectionDef[] | undefined, value: unknown, path: string): unknown {
  if (Array.isArray(value)) return value.map((v, i) => typed(sections, v, `${path}.${i}`));
  if (!value || typeof value !== 'object') return value ?? null;
  const kept = Object.keys(value).sort().flatMap((k) => {
    const at = `${path}.${k}`;
    const v = isCalculatedPath(sections, at) ? null : typed(sections, (value as Record<string, unknown>)[k], at);
    return v === null ? [] : [[k, v] as const];
  });
  return Object.fromEntries(kept);
}

/** Has nothing been typed at this path since the copy was taken? */
function unchanged(sections: SectionDef[] | undefined, screen: Answers, sent: Answers, path: string): boolean {
  const at = (answers: Answers) => {
    const read = readPath(answers, path);
    return JSON.stringify(read.found ? typed(sections, read.value, path) : null);
  };
  return at(screen) === at(sent);
}

/**
 * The copy of what a save sends. A row the server did not hold and that no changed path names (one just added, still
 * blank) was not sent: it is left off, and so counts as added after the send.
 */
export function sentCopy(sections: SectionDef[] | undefined, current: Answers, baseline: Answers | null, paths: string[]): Answers {
  const sent = clone(current);
  for (const table of tablesIn(sections, sent)) {
    const rows = rowsAt(sent, table);
    if (!rows || paths.includes(table)) continue;
    const named = paths.map((p) => rowOf(p, table)?.index ?? -1);
    rows.length = Math.min(rows.length, Math.max(rowsAt(baseline ?? {}, table)?.length ?? 0, ...named.map((i) => i + 1)));
  }
  return sent;
}

/** The server's row with the screen's values at what is still to be sent; the screen's row when all of it is. */
function overlay(stored: unknown, mine: unknown, row: string, dirty: string[]): unknown {
  if (stored === undefined || dirty.includes(row)) return mine;
  const out = clone(stored) as Answers;
  for (const path of dirty.filter((p) => p.startsWith(`${row}.`))) {
    const cell = path.slice(row.length + 1);
    const read = readPath((mine ?? {}) as Answers, cell);
    if (read.found) writePath(out, cell, clone(read.value));
    else removePath(out, cell);
  }
  return out;
}

/**
 * After a save: a sent value unchanged since is settled and the server's replaces it; what changed stays to be sent.
 * A row the server dropped at the end (every sent row after it dropped too) stays on the screen after the server's
 * rows; any other dropped row leaves it, unless it was typed in again, and then the whole table is sent next time.
 *
 * `removed` names the tables a row was removed from while the save was on its way. `keep` lists what stays to be sent
 * although it did not change (the paths of a conflict). `renumber` gives a path of the sent rows its number now.
 */
export function afterSave(input: {
  sections: SectionDef[] | undefined;
  changed: string[];
  sent: Answers;
  local: Answers;
  server: Answers;
  dropped?: DroppedRows;
  removed?: ReadonlySet<string>;
  keep?: string[];
}): { answers: Answers; dirty: string[]; renumber: (path: string) => string } {
  const { sections, sent, local, server, keep = [] } = input;
  let dirty = editedPaths(sections, input.changed).filter((p) => keep.includes(p) || !unchanged(sections, local, sent, p));
  const answers = clone(server);
  const tables: string[] = [];
  const renumbered = new Map<string, Map<number, number>>();
  const renumber = (path: string) => {
    for (const [table, moved] of renumbered) {
      const at = rowOf(path, table);
      const to = at ? moved.get(at.index) : undefined;
      if (at && to !== undefined) return `${table}.${to}${at.rest}`;
    }
    return path;
  };

  for (const table of tablesIn(sections, local)) {
    const mine = rowsAt(local, table);
    if (!mine) continue;
    tables.push(table);
    const inTable = (p: string) => p === table || p.startsWith(`${table}.`);
    if (input.removed?.has(table)) {
      // The row numbers on the screen are no longer the sent ones: the screen's table is what is sent next.
      writePath(answers, table, clone(mine));
      dirty = [...dirty.filter((p) => !inTable(p)), table];
      continue;
    }
    const before = rowsAt(sent, table) ?? [];
    const theirs = rowsAt(server, table) ?? [];
    const gone = new Set(input.dropped?.[table] ?? []);
    const trailing = (i: number) => before.slice(i).every((_, k) => gone.has(i + k));
    const touched = (i: number) => dirty.some((p) => p === table || rowOf(p, table)?.index === i);
    const rows: unknown[] = [];
    const after: number[] = [];
    const moved = new Map<number, number>();
    let next = 0;
    let whole = false;
    mine.forEach((row, i) => {
      if (i >= before.length || trailing(i)) return void after.push(i);
      let stored: unknown;
      if (gone.has(i)) {
        if (!touched(i)) return;
        whole = true;
      } else if (next >= theirs.length) return void after.push(i);
      else stored = theirs[next++];
      moved.set(i, rows.length);
      rows.push(overlay(stored, row, `${table}.${i}`, dirty));
    });
    rows.push(...theirs.slice(next));
    for (const i of after) {
      moved.set(i, rows.length);
      rows.push(mine[i]);
    }
    if (rows.length > 0 || readPath(server, table).found) writePath(answers, table, clone(rows));
    renumbered.set(table, moved);
    const kept = dirty.flatMap((p) => {
      const at = rowOf(p, table);
      if (!at) return [p];
      return moved.has(at.index) ? [renumber(p)] : [];
    });
    dirty = whole ? [...dirty.filter((p) => !inTable(p)), table] : kept;
  }

  // Everything outside the tables: what is still to be sent stays as the screen shows it.
  for (const path of dirty) {
    if (tables.some((t) => path === t || path.startsWith(`${t}.`))) continue;
    const read = readPath(local, path);
    if (read.found) writePath(answers, path, clone(read.value));
    else removePath(answers, path);
  }
  return { answers, dirty: [...new Set(dirty)], renumber };
}

/**
 * A newer server copy under the screen's pending changes. The screen's rows that the server has not got yet go after
 * the server's rows, never in the place of one a co-editor added.
 */
export function afterPoll(
  sections: SectionDef[] | undefined,
  local: Answers,
  baseline: Answers | null,
  remote: Answers,
  pending: string[],
): { answers: Answers; pending: string[] } {
  const extras = tablesIn(sections, local).flatMap((table) => {
    const from = rowsAt(baseline ?? {}, table)?.length ?? 0;
    const rows = rowsAt(local, table)?.slice(from) ?? [];
    return rows.length > 0 ? [{ table, from, rows }] : [];
  });
  const inExtras = (path: string) => extras.some(({ table, from }) => path === table || (rowOf(path, table)?.index ?? -1) >= from);
  const { merged } = mergeRemoteAnswers(local, remote, pending.filter((p) => !inExtras(p)));
  let paths = pending;
  for (const { table, from, rows } of extras) {
    const theirs = rowsAt(merged, table) ?? [];
    writePath(merged, table, [...theirs, ...clone(rows)]);
    paths = paths.flatMap((p) => {
      if (p === table) return rows.map((_, k) => `${table}.${theirs.length + k}`);
      const at = rowOf(p, table);
      return at && at.index >= from ? [`${table}.${theirs.length + at.index - from}${at.rest}`] : [p];
    });
  }
  return { answers: merged, pending: paths };
}

/** A save refused as a conflict keeps the conflict paths, and everything the save did not send (L334.7). */
export function conflictKeeps(changed: string[], conflicts: string[], sentPaths: string[]): string[] {
  return changed.filter((p) => conflicts.includes(p) || !sentPaths.includes(p));
}
