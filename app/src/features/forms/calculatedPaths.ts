import { readPath } from './paths';
import type { Answers, SectionDef } from './types';

/**
 * True for an answers path the server works out itself: a field or column with a `calc`, and every cell of a `_totals` row.
 * The client recalculates these for instant feedback and its diff then lists them, but an edit must send only what the user
 * typed: a path in `changed_paths` counts as typed, so the server would show a total as a second edit of the field and the
 * recalculated cells (including ones the stored report never matched) as changes nobody made (L194.5).
 */
export function isCalculatedPath(sections: SectionDef[] | undefined, path: string): boolean {
  const seg = path.split('.');
  if (seg.includes('_totals')) return true;
  const section = (sections ?? []).find((s) => s.key === seg[0]);
  if (!section || seg.length < 2) return false;
  switch (section.layout) {
    case 'fields':
    case 'narrative':
    case 'declaration':
    case 'two_column_items':
      return !!(section.fields ?? section.items ?? []).find((f) => f.key === seg[1])?.calc;
    case 'table':
      return !!(section.rows ?? []).find((r) => r.key === seg[1])?.calc;
    case 'matrix':
    case 'church_table':
      return seg.length >= 3 && !!(section.columns ?? []).find((c) => c.key === seg[seg.length - 1])?.calc;
    case 'repeating_table':
      return seg.length >= 3 && !!(section.columns ?? []).find((c) => c.key === seg[2])?.calc;
    case 'blocks':
      // `section.block.inner.…`: the rest is a path of the block's own small form.
      return isCalculatedPath(section.block_sections, seg.slice(2).join('.'));
    default:
      return false;
  }
}

const isBlankCell = (v: unknown) => v === null || v === undefined || v === '' || (Array.isArray(v) && v.length === 0);

/** A repeating table's row in which no input cell is filled: the server drops it (L327.2). */
function isBlankRow(section: SectionDef, row: unknown): boolean {
  const cells = (row ?? {}) as Record<string, unknown>;
  return (section.columns ?? []).every((c) => !!c.calc || isBlankCell(cells[c.key]));
}

/**
 * The server's answers with the screen's blank rows put back where they were (L332): a row just added does not vanish
 * before something is typed in it. Only as many as the server holds fewer rows than the screen.
 */
export function keepBlankRows(sections: SectionDef[] | undefined, local: Answers, server: Answers): Answers {
  const out: Answers = { ...server };
  for (const section of sections ?? []) {
    const mine = local[section.key];
    if (section.layout !== 'repeating_table' || !Array.isArray(mine)) continue;
    const theirs = Array.isArray(server[section.key]) ? [...(server[section.key] as unknown[])] : [];
    let missing = mine.length - theirs.length;
    if (missing <= 0) continue;
    const rows: unknown[] = [];
    for (const row of mine) {
      if (missing > 0 && isBlankRow(section, row)) {
        rows.push(row);
        missing--;
      } else if (theirs.length > 0) rows.push(theirs.shift());
    }
    out[section.key] = [...rows, ...theirs];
  }
  return out;
}

/** A value as it is compared: without calculated and empty cells, its keys in one order. */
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

/**
 * The paths still to be sent after a save: those whose value on the screen differs from the server's answer. Never a
 * value the server is bound to answer differently, or one disagreement would save without end: a calculated one, which
 * the answer replaces (L331.3), and a blank row the server dropped (L332).
 */
export function dirtyAfterSave(sections: SectionDef[] | undefined, changed: string[], local: Answers, server: Answers): string[] {
  const shown = keepBlankRows(sections, local, server);
  const at = (answers: Answers, path: string) => {
    const read = readPath(answers, path);
    return JSON.stringify(read.found ? typed(sections, read.value, path) : null);
  };
  return editedPaths(sections, changed).filter((p) => at(local, p) !== at(shown, p));
}

/** The changed paths an edit sends: the typed ones, without the figures the server recalculates. */
export function editedPaths(sections: SectionDef[] | undefined, changed: string[]): string[] {
  return [...new Set(changed)].filter((p) => !isCalculatedPath(sections, p));
}

/** What a person counts as their own changes: the typed paths, or all of them when none is typed. */
export function typedPaths(sections: SectionDef[] | undefined, changed: string[]): string[] {
  const typed = editedPaths(sections, changed);
  return typed.length > 0 ? typed : changed;
}
