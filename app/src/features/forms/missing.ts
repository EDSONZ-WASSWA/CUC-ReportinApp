/** Required-but-empty inputs in one section — the "items to fix" box on the fill screen. */
import { label, type FieldDef, type Label, type RowDef, type SectionDef } from './types';

function isFilled(v: unknown): boolean {
  return v !== null && v !== undefined && v !== '';
}

export function missingFields(section: SectionDef, data: unknown, max = 3): string[] {
  const out: string[] = [];
  const push = (text: string) => { if (out.length < max) out.push(text); };

  const scalarMissing = (fields: (FieldDef | RowDef)[], d: Record<string, unknown> | undefined, rows = false) => {
    for (const f of fields) {
      if (f.type === 'heading' || f.type === 'blank' || f.calc || f.type === 'auto' || !f.required) continue;
      if (!isFilled(d?.[f.key])) {
        push(rows ? `Row ${'no' in f ? f.no ?? f.key : f.key} is empty.` : `${label(f.label as Label)} is empty.`);
      }
    }
  };

  const d = data as Record<string, unknown> | undefined;
  switch (section.layout) {
    case 'fields':
    case 'narrative':
    case 'declaration':
      scalarMissing(section.fields ?? [], d);
      break;
    case 'two_column_items':
      scalarMissing(section.items ?? [], d);
      break;
    case 'table':
      scalarMissing(section.rows ?? [], d, true);
      break;
    case 'matrix':
    case 'church_table': {
      const cols = (section.columns ?? []).filter((c) => !c.calc && !c.read_only && !c.carry_forward && c.required);
      for (const [rowKey, row] of Object.entries((d ?? {}) as Record<string, Record<string, unknown>>)) {
        if (rowKey === '_totals' || !row || typeof row !== 'object') continue;
        for (const col of cols) {
          if (!isFilled(row[col.key])) push(`${rowKey}: ${label(col.label)} is empty.`);
        }
      }
      break;
    }
  }

  return out;
}
