/** Per-section completion counts for the phone stepper badges. */
import type { FieldDef, SectionDef } from './types';

function isFilled(v: unknown): boolean {
  return v !== null && v !== undefined && v !== '';
}

function countFields(fields: FieldDef[], data: Record<string, unknown> | undefined): { done: number; total: number } {
  let done = 0;
  let total = 0;
  for (const f of fields) {
    if (f.type === 'heading' || f.type === 'blank' || f.calc || f.type === 'auto') continue;
    total++;
    if (isFilled(data?.[f.key])) done++;
  }
  return { done, total };
}

/** Count filled vs total inputs for one section (all layouts). */
export function sectionProgress(section: SectionDef, data: unknown): { done: number; total: number } {
  let done = 0;
  let total = 0;
  const add = (p: { done: number; total: number }) => { done += p.done; total += p.total; };

  switch (section.layout) {
    case 'fields':
    case 'narrative':
    case 'declaration':
      add(countFields(section.fields ?? [], data as Record<string, unknown>));
      break;
    case 'two_column_items':
      add(countFields(section.items ?? [], data as Record<string, unknown>));
      break;
    case 'table':
      add(countFields((section.rows ?? []).filter((r) => r.type !== 'heading' && r.type !== 'blank'), data as Record<string, unknown>));
      break;
    case 'matrix': {
      const rows = section.rows ?? [];
      const cols = (section.columns ?? []).filter((c) => !c.calc && !c.read_only);
      const d = (data ?? {}) as Record<string, Record<string, unknown>>;
      for (const row of rows) {
        for (const col of cols) {
          total++;
          if (isFilled(d[row.key]?.[col.key])) done++;
        }
      }
      break;
    }
    case 'church_table': {
      const cols = (section.columns ?? []).filter((c) => !c.calc && !c.read_only && !c.carry_forward);
      const d = (data ?? {}) as Record<string, Record<string, unknown>>;
      for (const [rowKey, row] of Object.entries(d)) {
        if (rowKey === '_totals' || !row || typeof row !== 'object') continue;
        for (const col of cols) {
          total++;
          if (isFilled(row[col.key])) done++;
        }
      }
      break;
    }
    case 'repeating_table': {
      const cols = (section.columns ?? []).filter((c) => !c.calc && !c.read_only);
      for (const row of Array.isArray(data) ? data : []) {
        if (!row || typeof row !== 'object') continue;
        const filled = cols.filter((c) => isFilled((row as Record<string, unknown>)[c.key])).length;
        total += 1;
        if (filled > 0) done += 1; // a started row counts once
      }
      break;
    }
    case 'blocks': {
      const d = (data ?? {}) as Record<string, Record<string, unknown>>;
      for (const [blockKey, block] of Object.entries(d)) {
        if (blockKey.startsWith('_') && blockKey !== '_district') continue;
        for (const inner of section.block_sections ?? []) {
          const p = sectionProgress(inner, block?.[inner.key]);
          add(p);
        }
      }
      break;
    }
  }
  return { done, total };
}
