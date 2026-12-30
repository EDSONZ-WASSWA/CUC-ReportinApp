/** A conflict over a whole table or row, in words a person can read: names and the amounts that differ (L337). */
type Row = Record<string, unknown>;

const blank = (v: unknown) => v === null || v === undefined || v === '';
const shownKey = (k: string) => !k.startsWith('_') && !k.endsWith('_total');
const word = (v: unknown) => (typeof v === 'object' ? ((v as { name?: string } | null)?.name ?? '') : String(v));
const nameOf = (row: Row) => Object.values(row).map((v) => (v && typeof v === 'object' ? (v as { name?: string }).name : undefined)).find(Boolean);
export const isTable = (v: unknown): v is Row[] => Array.isArray(v) && v.some((r) => !!r && typeof r === 'object');

/** What a row holds, to tell it apart. */
export const rowText = (row: unknown) => Object.entries((row ?? {}) as Row)
  .filter(([k, v]) => shownKey(k) && !blank(v))
  .map(([, v]) => word(v))
  .filter(Boolean)
  .join(' · ');

/**
 * One side of a table conflict: a line for each of its rows that the other side does not hold the same, with the row's
 * number, its name and the cells that differ. Rows are paired by id, else by place (only for showing them).
 */
export function tableText(side: unknown, other: unknown, columnLabel: (key: string) => string): string {
  const others = isTable(other) ? other : [];
  return (isTable(side) ? side : []).flatMap((row, i) => {
    const pair = (row._row ? others.find((o) => o._row === row._row) : others[i]) ?? {};
    const cells = Object.keys(row).filter((k) => shownKey(k) && !blank(row[k]) && JSON.stringify(row[k]) !== JSON.stringify(pair[k]));
    if (cells.length === 0) return [];
    const name = nameOf(row);
    const rest = cells.map((k) => [k, word(row[k])] as const).filter(([, text]) => text !== name).map(([k, text]) => `${columnLabel(k)} ${text}`);
    return [`${i + 1}. ${[name, ...rest].filter(Boolean).join(' · ')}`];
  }).join('\n');
}
