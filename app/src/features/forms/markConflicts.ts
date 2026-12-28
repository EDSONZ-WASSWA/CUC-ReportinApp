/**
 * Marks and typed values (L196.3 to L196.5), pure.
 * A "not applicable" mark inside a blocks section is `<section>.<block>.<field>`; outside blocks it is the bare field key.
 */

/**
 * The mark key of a field. Inside a block the section prefix is `<section>.<blockKey>.<inner section>`, and the server's
 * key is `<section>.<blockKey>.<fieldKey>` without the inner section (L196.3); elsewhere it is the bare field key.
 */
export function markKey(prefix: string, fieldKey: string): string {
  const parts = prefix.split('.');
  return parts.length >= 3 ? `${parts[0]}.${parts[1]}.${fieldKey}` : fieldKey;
}

/** True when the answer path `<section>.<blockKey>.<inner section>.<field>` is the field a block mark key names. */
function blockMarkCovers(key: string, path: string): boolean {
  const k = key.split('.');
  const p = path.split('.');
  return k.length === 3 && p.length === 4 && p[0] === k[0] && p[1] === k[1] && p[3] === k[2];
}

/**
 * After a save: the marks still touched stay in `changed_paths`, and a mark toggled again while the save was in flight
 * is not lost (the answers never hold `na_flags.<key>`, so the value diff cannot see it).
 */
export function settleMarks(sent: Record<string, boolean>, touched: Record<string, boolean>): { touched: Record<string, boolean>; paths: string[] } {
  const rest = { ...touched };
  for (const k of Object.keys(sent)) if (rest[k] === sent[k]) delete rest[k];
  return { touched: rest, paths: Object.keys(rest).map((k) => `na_flags.${k}`) };
}

/** True when a mark the server holds covers this answer path (it has no value then). */
export function coveredByMark(path: string, marks: Record<string, boolean>): boolean {
  return Object.entries(marks).some(([k, on]) => on && (k.includes('.') ? blockMarkCovers(k, path) : path.split('.').length === 2 && path.endsWith(`.${k}`)));
}

/** Drops from the dirty paths every answer path a held mark covers, so a dropped value is never re-sent in a loop. */
export function dropCovered(paths: string[], marks: Record<string, boolean>): { kept: string[]; dropped: string[] } {
  const kept: string[] = [];
  const dropped: string[] = [];
  for (const p of paths) (!p.startsWith('na_flags.') && coveredByMark(p, marks) ? dropped : kept).push(p);
  return { kept, dropped };
}

/** One entry of a `409 draft_conflict` where a mark and a typed value met (L196.5). */
export type MarkConflict = {
  path: string; theirs: boolean; mine: boolean; value_path: string; value: unknown;
  by?: { id: number; name: string | null } | null; at?: string;
};

export function isMarkConflict(c: { path: string; theirs?: unknown; value_path?: unknown }): c is MarkConflict {
  return c.path.startsWith('na_flags.') && typeof c.theirs === 'boolean' && typeof c.value_path === 'string';
}

/** What the server sends instead of members' giving to a caller outside D2 (L196.6). */
export const MASK = '•••';
export const isMasked = (v: unknown): boolean => v === MASK;

export type Side = { kind: 'na' } | { kind: 'masked' } | { kind: 'value'; value: unknown };

/** One side of a plain two-values conflict: a masked value is "a value you cannot see", never the dots. */
export function valueSide(v: unknown): Side {
  return isMasked(v) ? { kind: 'masked' } : { kind: 'value', value: v };
}

/** A plain conflict: keeping "theirs" when their value is masked sends nothing and writes nothing (never "•••" as an answer). */
export function keepsTheirsMasked(c: { theirs: unknown }, choice: 'theirs' | 'mine'): boolean {
  return choice === 'theirs' && isMasked(c.theirs);
}

/** What each side did, for the dialog: "<by> marked this not applicable" or "<by> typed <value>" against yours. */
export function markConflictSides(c: MarkConflict, myValue: unknown): { theirs: Side; mine: Side } {
  return {
    theirs: c.theirs ? { kind: 'na' } : valueSide(c.value),
    mine: c.mine ? { kind: 'na' } : valueSide(myValue),
  };
}

/**
 * What the choice re-sends. Keeping the mark re-sends the mark path. Keeping the value re-sends the lifted mark and the
 * value path with the value. Every re-sent path also goes in `resolved_paths`.
 */
export function resolveMarkConflict(c: MarkConflict, choice: 'theirs' | 'mine', myValue: unknown): {
  key: string; mark: boolean; valuePath: string; value: unknown; paths: string[]; resolved: string[]; skipValue: boolean;
} {
  const key = c.path.slice('na_flags.'.length);
  const mark = choice === 'theirs' ? c.theirs : c.mine;
  if (mark) return { key, mark, valuePath: c.value_path, value: undefined, paths: [c.path], resolved: [c.path], skipValue: false };
  const value = choice === 'theirs' ? c.value : myValue;
  // Their typed value is masked: lift nothing we cannot show and send only the mark path, never "•••" as an answer.
  if (isMasked(value)) return { key, mark, valuePath: c.value_path, value: undefined, paths: [c.path], resolved: [c.path], skipValue: true };
  return { key, mark, valuePath: c.value_path, value, paths: [c.path, c.value_path], resolved: [c.path, c.value_path], skipValue: false };
}
