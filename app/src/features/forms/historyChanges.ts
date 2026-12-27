/** One row of `GET /submissions/{id}/changes` (API_CONTRACT). Members' giving rows come from the server only; the app never makes one. */
export type FieldChange = {
  /** The revision number of the edit (the same as `GET /submissions/{id}/revisions` gives it); null for a change with no revision (L195). */
  version?: number | null;
  field_path: string;
  old_value: unknown;
  new_value: unknown;
  user: { id: number; name: string } | null;
  reason?: string | null;
  at: string;
};

export type RevisionLike = { action: string; version: number };

/**
 * Sorts the field changes under the revision they belong to, by `version` (L195, L194.11). Returns, per revision index,
 * its changes in the server's order; a change with a null or unknown `version` comes back in `rest`, so none is lost.
 */
export function changesByRevision(revisions: RevisionLike[], changes: FieldChange[]): { byRevision: Record<number, FieldChange[]>; rest: FieldChange[] } {
  const byRevision: Record<number, FieldChange[]> = {};
  const rest: FieldChange[] = [];
  for (const c of changes) {
    const i = c.version == null ? -1 : revisions.findIndex((r) => r.version === c.version);
    if (i >= 0) (byRevision[i] ??= []).push(c);
    else rest.push(c);
  }
  return { byRevision, rest };
}
