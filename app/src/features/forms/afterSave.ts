/**
 * L334, L335: what the screen holds and what stays to be sent once a save, a poll or a refused save has answered. The
 * app goes by facts: what was sent, what changed on the screen since, the rows the server says it dropped, and the
 * id of each row. A row is never matched by its place, and no save path names one by place.
 */
import { editedPaths, isCalculatedPath } from './calculatedPaths';
import { diffPaths, readPath, removePath, writePath } from './paths';
import type { Answers, SectionDef } from './types';

/** `dropped_rows` and `removed_rows`: by table, the ids of its rows. */
export type RowsByTable = Record<string, string[]>;

/** A difference found on this device: a row someone removed, or the field being typed changed by someone else. */
export type DeviceConflict = { path: string; theirs: unknown; mine: unknown; by: null; at: string; reason?: 'row_removed' };

/** One waiting conflict per path: the first one found stays (the server's is listed first, and names who). */
export function addConflicts<T extends { path: string }>(held: T[], found: T[]): T[] {
  const paths = new Set(held.map((c) => c.path));
  const fresh = found.filter((c) => !paths.has(c.path) && !!paths.add(c.path));
  return fresh.length === 0 ? held : [...held, ...fresh];
}

/** A 409 lists a removed row cell by cell; the user decides once for the row. */
export function oneEntryPerRow<T extends { path: string; mine: unknown; reason?: string }>(list: T[], answers: Answers): T[] {
  const out = new Map<string, T>();
  for (const c of list) {
    const at = c.reason === 'row_removed' ? rowPath(c.path) : null;
    if (!at) out.set(c.path, c);
    else out.set(at.row, { ...c, path: at.row, theirs: null, mine: readPath(answers, at.row).value });
  }
  return [...out.values()];
}

type Row = Record<string, unknown>;

const clone = <T>(v: T): T => (v === undefined ? v : (JSON.parse(JSON.stringify(v)) as T));
const isBlankValue = (v: unknown) => v === null || v === undefined || v === '';

/** The table, row id and column of a path that names a row by id. */
export function rowPath(path: string): { table: string; id: string; row: string; column: string } | null {
  const parts = path.split('.');
  const at = parts.findIndex((p) => p.startsWith('~'));
  if (at < 1) return null;
  const table = parts.slice(0, at).join('.');
  return { table, id: parts[at]!.slice(1), row: `${table}.${parts[at]}`, column: parts.slice(at + 1).join('.') };
}

/** A poll's answer at or before the version the screen already has holds no newer answers (L336). */
export const isOldAnswer = (polled: number | undefined, mine: number) => polled !== undefined && polled <= mine;

/** A save's or a refusal's copy from before the screen's (another save's answer came first) is not taken over it (L337). */
export const isBehind = (version: number | undefined, mine: number) => version !== undefined && version < mine;

/** One of the paths lies inside the other. */
export const overlaps = (a: string, b: string) => a === b || a.startsWith(`${b}.`) || b.startsWith(`${a}.`);

const rowsAt = (answers: Answers, table: string): Row[] => {
  const value = readPath(answers, table).value;
  return Array.isArray(value) ? (value as Row[]) : [];
};
const rowById = (answers: Answers, table: string, id: string) => rowsAt(answers, table).find((r) => r?._row === id);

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

/** A value as it is compared: without calculated and empty cells, its keys in one order. */
function typed(sections: SectionDef[] | undefined, value: unknown, path: string): unknown {
  if (Array.isArray(value)) return value.map((v, i) => typed(sections, v, `${path}.${i}`));
  if (!value || typeof value !== 'object') return isBlankValue(value) ? null : value;
  const kept = Object.keys(value).sort().flatMap((k) => {
    const at = `${path}.${k}`;
    const v = k === '_row' || isCalculatedPath(sections, at) ? null : typed(sections, (value as Row)[k], at);
    return v === null ? [] : [[k, v] as const];
  });
  return Object.fromEntries(kept);
}

/** Outer spaces alone are never someone else's change: a server may cut them from what was sent. */
function trimmedSame(sections: SectionDef[] | undefined, a: Answers, b: Answers, path: string): boolean {
  const at = (answers: Answers) => {
    const value = typed(sections, readPath(answers, path).value ?? null, path);
    return JSON.stringify(typeof value === 'string' ? value.trim() : value);
  };
  return at(a) === at(b);
}

/** Do the two documents hold the same at this path? */
function same(sections: SectionDef[] | undefined, a: Answers, b: Answers, path: string): boolean {
  const at = (answers: Answers) => {
    return JSON.stringify(typed(sections, readPath(answers, path).value ?? null, path));
  };
  return at(a) === at(b);
}

/** L327.2, the server's rule: no input cell holds a value. A list counts as filled; a seeded or derived row is never blank. */
function isBlankRow(sections: SectionDef[] | undefined, table: string, row: Row): boolean {
  const key = table.split('.').pop()!;
  const all = [...(sections ?? []), ...(sections ?? []).flatMap((s) => s.block_sections ?? [])];
  const section = all.find((s) => s.key === key && s.layout === 'repeating_table') as (SectionDef & { derive_rows?: unknown; seed_rows?: unknown[] }) | undefined;
  if (!section || section.derive_rows || (section.seed_rows?.length ?? 0) > 0) return false;
  return (section.columns ?? []).every((c) => !!c.calc || !!c.read_only || isBlankValue(row[c.key]));
}

/** A path into a table that holds a row without an id, or that names a row by place, becomes the table's own (L336). */
function byTable(answers: Answers, path: string): string {
  const parts = path.split('.');
  let node: unknown = answers;
  for (let i = 0; i < parts.length; i++) {
    if (Array.isArray(node) && node.some((r) => !!r && typeof r === 'object')) {
      const rows = node as (Row | null)[];
      if (/^\d+$/.test(parts[i]!) || !rows.every((r) => typeof r?._row === 'string')) return parts.slice(0, i).join('.');
      node = rows.find((r) => `~${r!._row}` === parts[i]);
    } else node = (node as Row | undefined)?.[parts[i]!];
  }
  return path;
}

/**
 * The paths a save sends now. Left out: the calculated ones, those of a conflict the user has not decided (L335.5),
 * and a row this device added that is still blank or was removed again before the server ever had it (L335.3).
 */
export function sendable(input: {
  sections: SectionDef[] | undefined;
  changed: string[];
  current: Answers;
  baseline: Answers | null;
  held?: string[];
  sentRows?: ReadonlySet<string>;
}): string[] {
  const { sections, current, baseline, held = [], sentRows } = input;
  const out = editedPaths(sections, input.changed).flatMap((changed) => {
    const path = byTable(current, changed);
    if (held.some((h) => overlaps(path, h))) return [];
    const at = rowPath(path);
    if (!at) return [path];
    const known = sentRows?.has(at.id) || !!rowById(baseline ?? {}, at.table, at.id);
    const row = rowById(current, at.table, at.id);
    // A removed row goes as the row itself, never cell by cell.
    if (!row) return known ? [at.row] : [];
    return known || !isBlankRow(sections, at.table, row) ? [path] : [];
  });
  return [...new Set(out)];
}

/**
 * The screen under a newer server copy. Each row is the server's row with the same id, with the screen's still-changed
 * cells over it. A row the server does not hold stays only while this device added it and has not sent it, or while the
 * user has changed it (a conflict). After a save, `sent` is the copy that went: a value unchanged since is settled.
 */
export function reconcile(input: {
  sections: SectionDef[] | undefined;
  changed: string[];
  /** The server copy the screen was built on. */
  base: Answers | null;
  local: Answers;
  server: Answers;
  sent?: Answers;
  sentPaths?: string[];
  /** The server copy the screen last had, when `server` may hold other people's newer work (L335.8). */
  seen?: Answers | null;
  /** Paths of other saves still on their way: what the server holds there may be the screen's own. */
  inFlight?: string[];
  dropped?: RowsByTable;
  /** Paths that stay the screen's whatever the server holds: an undecided conflict's. */
  held?: string[];
  /** The path of the field being typed: nothing overwrites it. */
  focus?: string | null;
}): { answers: Answers; dirty: string[]; conflicts: DeviceConflict[] } {
  const { sections, local, server, sent, held = [], focus } = input;
  const base = input.base ?? {};
  // Ids are unique, so the table's name (which a version move may change) does not matter.
  const dropped = new Set(Object.values(input.dropped ?? {}).flat());
  const sentIds = new Set((input.sentPaths ?? []).flatMap((p) => rowPath(p)?.id ?? []));
  const before = sent ?? base;
  const conflicts: DeviceConflict[] = [];
  const conflict = (path: string, reason?: 'row_removed') => {
    if (!conflicts.some((c) => c.path === path)) {
      conflicts.push({ path, theirs: readPath(server, path).value ?? null, mine: readPath(local, path).value ?? null, by: null, at: new Date().toISOString(), reason });
    }
  };
  const isHeld = (path: string) => held.some((h) => overlaps(path, h));

  // L335.8: the server's copy moved at a path the screen changed and has not sent: someone else wrote there. Two
  // server copies are compared, so a choice once made is not asked again. The same value on both sides needs none.
  const unsent = [...(input.sentPaths ?? []), ...(input.inFlight ?? [])];
  const changed = editedPaths(sections, input.changed).flatMap((path) => {
    const seen = input.seen;
    if (!seen || isHeld(path) || unsent.some((p) => overlaps(p, path))) return [path];
    const at = rowPath(path);
    if (at && (!rowById(seen, at.table, at.id) || !rowById(server, at.table, at.id))) return [path];
    if (same(sections, seen, server, path) || same(sections, local, server, path)) return [path];
    const mine = readPath(local, path).value;
    // A whole node written here for the first time goes field by field, so what the other person put in it stays.
    if (!at && mine && typeof mine === 'object' && !Array.isArray(mine)) {
      const was = (readPath(seen, path).value ?? {}) as Answers;
      return diffPaths(was, mine as Answers, path).flatMap((leaf) => {
        if (!same(sections, seen, server, leaf) && !same(sections, local, server, leaf)) conflict(leaf);
        return [leaf];
      });
    }
    conflict(path);
    return [path];
  });

  const dirty: string[] = [];
  for (const path of changed) {
    const at = rowPath(path);
    if (!at) {
      if (!sent || isHeld(path) || !same(sections, local, sent, path)) dirty.push(path);
      continue;
    }
    const mine = rowById(local, at.table, at.id);
    const theirs = rowById(server, at.table, at.id);
    if (!mine) {
      // Removed on the screen: still to be sent while the server holds the row.
      if (theirs) dirty.push(at.row);
      else if (isHeld(path)) dirty.push(path);
    } else if (!theirs) {
      const went = sent ? sentIds.has(at.id) : !!rowById(base, at.table, at.id);
      if (!went) {
        dirty.push(sent && !rowById(sent, at.table, at.id) ? at.row : path);
      } else if (dropped.has(at.id)) {
        if (!same(sections, local, before, at.row)) dirty.push(at.row);
      } else if (!sent || isHeld(path) || !same(sections, local, sent, path)) {
        // Someone removed the row the user has changed.
        dirty.push(path);
        conflict(at.row, 'row_removed');
      }
    } else if (!sent || isHeld(path)) {
      dirty.push(path);
    } else if (!same(sections, local, sent, path)) {
      const was = rowById(sent, at.table, at.id);
      // The server has the row now: what changed since goes cell by cell, so a co-editor's cells stay.
      if (at.column || !was) dirty.push(path);
      else {
        for (const column of new Set([...Object.keys(mine), ...Object.keys(was)])) {
          const cell = `${at.row}.${column}`;
          if (column !== '_row' && !isCalculatedPath(sections, cell) && !same(sections, local, sent, cell)) dirty.push(cell);
        }
      }
    }
  }

  // The field being typed is not overwritten; a change someone else made to it is a conflict.
  // A field in a row without an id is left to the whole table's own path (L336).
  const focused = focus && !isHeld(focus) && readPath(local, focus).found && byTable(local, focus) === focus ? focus : null;
  if (focused) {
    const at = rowPath(focused);
    if (at && !rowById(server, at.table, at.id)) {
      // The row went while one of its fields had the cursor.
      if (rowById(before, at.table, at.id) && !dropped.has(at.id)) {
        dirty.push(focused);
        conflict(at.row, 'row_removed');
      }
    } else if (!same(sections, local, server, focused) && !trimmedSame(sections, server, before, focused)) {
      dirty.push(focused);
      conflict(focused);
    }
  }

  const answers = clone(server);
  const tables = tablesIn(sections, local);
  for (const table of tables) {
    const mineById = new Map(rowsAt(local, table).flatMap((r) => (typeof r?._row === 'string' ? [[r._row, r] as const] : [])));
    const theirs = rowsAt(server, table);
    const onServer = new Set(theirs.map((r) => r._row));
    // The server's rows in its order (the paper's numbering), each with what is still the screen's.
    const rows: Row[] = theirs.flatMap((stored) => {
      const id = typeof stored._row === 'string' ? stored._row : null;
      if (id === null) return [stored];
      const name = `${table}.~${id}`;
      const mine = mineById.get(id);
      // Removed here and not yet sent: it stays away.
      if (!mine) return dirty.includes(name) ? [] : [stored];
      const changed = dirty.filter((p) => overlaps(p, name));
      if (changed.includes(name)) return [mine];
      const row = clone(stored);
      for (const path of [...changed, ...(focused?.startsWith(`${name}.`) ? [focused] : [])]) {
        const cell = path.slice(name.length + 1);
        if (cell in mine) row[cell] = clone(mine[cell]);
        else delete row[cell];
      }
      return [row];
    });
    // Then the rows only this screen has.
    for (const [id, mine] of mineById) {
      if (onServer.has(id)) continue;
      const name = `${table}.~${id}`;
      const unsent = !sentIds.has(id) && !rowById(base, table, id) && !dropped.has(id);
      if (unsent || isHeld(name) || focused?.startsWith(`${name}.`) || dirty.some((p) => overlaps(p, name))) rows.push(mine);
    }
    if (rows.length > 0 || readPath(server, table).found) writePath(answers, table, clone(rows));
  }

  for (const path of [...dirty, ...(focused && !rowPath(focused) ? [focused] : [])]) {
    if (rowPath(path) && tables.includes(rowPath(path)!.table)) continue;
    const read = readPath(local, path);
    if (read.found) writePath(answers, path, clone(read.value));
    else removePath(answers, path);
  }
  return { answers, dirty: [...new Set(dirty)], conflicts };
}

/** The same path with a row named by its id, as the save protocol names it. */
export function byRowId(answers: Answers, path: string): string {
  const parts = path.split('.');
  let node: unknown = answers;
  return parts.map((part) => {
    const child = (node as Row | undefined)?.[part];
    const id = Array.isArray(node) ? (child as Row | undefined)?._row : undefined;
    node = child;
    return typeof id === 'string' ? `~${id}` : part;
  }).join('.');
}
