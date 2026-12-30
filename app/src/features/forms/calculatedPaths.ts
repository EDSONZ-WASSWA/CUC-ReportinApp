import type { SectionDef } from './types';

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

/** The changed paths an edit sends: the typed ones, without the figures the server recalculates. */
export function editedPaths(sections: SectionDef[] | undefined, changed: string[]): string[] {
  return [...new Set(changed)].filter((p) => !isCalculatedPath(sections, p));
}

/** What a person counts as their own changes: the typed paths, or all of them when none is typed. */
export function typedPaths(sections: SectionDef[] | undefined, changed: string[]): string[] {
  const typed = editedPaths(sections, changed);
  return typed.length > 0 ? typed : changed;
}
