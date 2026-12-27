/**
 * The edit dry run lists a warning once for every row it fires on, all with the same id, and the server takes the
 * acknowledgement by id (L182). One entry per id, in the order they first appear. A finding that names its row
 * (L194.4) lists the churches it fires on; "(×N)" stays only for findings with no row.
 */
export type Finding = { id: string; message: string; row?: string | null };
export type CountedWarning = { id: string; message: string; count: number; places: string[] };

/**
 * The church a finding's `row` names (L195). On a church table `row` is the answers key `church_<id>`, which is the key of
 * `names`; a finding inside a block is `<block key>.<row key>` and the block key before the first dot names the church.
 * A repeating-table index ("0"), a matrix row, `_district` and null name no church.
 */
export function rowName(row: string | null | undefined, names: Record<string, string>): string | null {
  if (!row) return null;
  return names[row] ?? names[row.split('.')[0]] ?? null;
}

export function groupWarnings(warnings: Finding[] | null | undefined, names: Record<string, string> = {}): CountedWarning[] {
  const byId = new Map<string, CountedWarning>();
  for (const w of warnings ?? []) {
    let g = byId.get(w.id);
    if (!g) { g = { id: w.id, message: w.message, count: 0, places: [] }; byId.set(w.id, g); }
    const place = rowName(w.row, names);
    if (place) { if (!g.places.includes(place)) g.places.push(place); } else g.count += 1;
  }
  return Array.from(byId.values());
}
