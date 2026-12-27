/**
 * The edit dry run lists a warning once for every row it fires on, all with the same id, and the server takes the
 * acknowledgement by id (L182). One entry per id with the number of places, in the order they first appear.
 */
export type CountedWarning = { id: string; message: string; count: number };

export function groupWarnings(warnings: { id: string; message: string }[] | null | undefined): CountedWarning[] {
  const byId = new Map<string, CountedWarning>();
  for (const w of warnings ?? []) {
    const seen = byId.get(w.id);
    if (seen) seen.count += 1;
    else byId.set(w.id, { id: w.id, message: w.message, count: 1 });
  }
  return Array.from(byId.values());
}
