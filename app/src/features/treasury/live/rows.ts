/** Turns a workspace answer into rows and columns (pure): `{data|rows: [...]}`, with nested per-fund objects spread. */
const HIDDEN = new Set(['currency', 'submission_id', 'church_id', 'id', 'period_id']);

export function rowsOf(payload: unknown): { columns: string[]; rows: Record<string, unknown>[] } {
  const body = payload as { data?: unknown; rows?: unknown; weeks?: unknown } | unknown[] | null | undefined;
  const list = Array.isArray(body) ? body : body?.data ?? body?.rows ?? body?.weeks;
  const source = Array.isArray(list) ? list : (list as { weeks?: unknown[] } | undefined)?.weeks ?? [];
  const rows = (source as Record<string, unknown>[]).map((row) => {
    const out: Record<string, unknown> = {};
    for (const [k, v] of Object.entries(row ?? {})) {
      // A map of figures (`months`, `funds`, `totals` by fund) becomes one column each; `{id, name}` stays one value.
      if (v && typeof v === 'object' && !Array.isArray(v) && !('name' in v) && !('label' in v)) Object.assign(out, v);
      else if (Array.isArray(v) && v.length > 0 && typeof v[0] === 'object' && v[0] !== null && 'fund' in v[0] && 'amount' in v[0]) {
        for (const f of v as { fund: string; label?: string; amount: string }[]) out[f.label ?? f.fund] = f.amount;
      } else out[k] = v;
    }
    return out;
  });
  const columns: string[] = [];
  for (const row of rows) for (const k of Object.keys(row)) if (!HIDDEN.has(k) && !columns.includes(k)) columns.push(k);
  return { columns, rows };
}
