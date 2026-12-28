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

/** " (Kireka, Matugga)" for named findings, " (×N)" for the ones with no church; both when an id has both (L196.10). */
export function placesText(w: { places: string[]; count: number }): string {
  const parts = [...w.places];
  if (w.count > 1 || (w.count === 1 && w.places.length > 0)) parts.push(`×${w.count}`);
  return parts.length > 0 ? ` (${parts.join(', ')})` : '';
}

/**
 * The body of a send or an edit for the ticked warnings (L196): the plain warning ids, and the notes keyed by plain id.
 * The server matches both by id, and a note key with a colon or a dot (`id:row`) is refused, so no row ever goes in a key.
 */
export function ackPayload(
  warnings: { id: string }[],
  ack: Record<string, boolean>,
  notes: Record<string, string>,
): { acknowledged_warnings: string[]; warning_notes: Record<string, string> } {
  const ids = [...new Set(warnings.map((w) => w.id))].filter((id) => ack[id]);
  return {
    acknowledged_warnings: ids,
    warning_notes: Object.fromEntries(ids.filter((id) => (notes[id] ?? '').trim() !== '').map((id) => [id, notes[id].trim()])),
  };
}
