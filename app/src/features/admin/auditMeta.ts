/**
 * Audit detail (docs/p5/DESIGN.md 7): `audit_logs.meta` is `{before, after, ...}`. This turns it into the rows of
 * the drawer's before and after table, and a short list of the other facts (version, checksum, note ...).
 * Definitions hold no answers, so there are no figures or giving to hide; tokens and passwords never reach
 * a meta (the server never writes them), and keys that sound like secrets are still left out here.
 */
export type AuditRow = { label: string; before: string; after: string };
export type AuditDetailModel = {
  /** Rows of the before and after table (a changed property, a status, a list). */
  rows: AuditRow[];
  /** Entries of `changes` (a draft save or a publish): path, before, after. */
  changes: AuditRow[];
  /** The other facts: version, checksum, request_id ... */
  facts: { label: string; value: string }[];
  truncated: boolean;
};

const SECRET = /pass(word)?|token|secret|authorization/i;

export function formatValue(v: unknown): string {
  if (v === null || v === undefined) return '';
  if (typeof v === 'string') return v;
  if (typeof v === 'number' || typeof v === 'boolean') return String(v);
  return JSON.stringify(v);
}

const isObj = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);

/** `before` and `after` side by side: object keys line up one row each; anything else is one row. */
export function beforeAfterRows(before: unknown, after: unknown): AuditRow[] {
  if (isObj(before) || isObj(after)) {
    const b = isObj(before) ? before : {};
    const a = isObj(after) ? after : {};
    const keys = [...new Set([...Object.keys(b), ...Object.keys(a)])];
    return keys.filter((k) => !SECRET.test(k)).map((k) => ({ label: k, before: formatValue(b[k]), after: formatValue(a[k]) }));
  }
  if (before === undefined && after === undefined) return [];
  return [{ label: '', before: formatValue(before), after: formatValue(after) }];
}

/** `redacted` keys (L243.3) came back null: each shows `hidden` in words, never an empty value. */
/** `contexts` names the giving-read contexts that have words of their own (L318); the rest show as stored. */
export function auditDetail(meta: unknown, redacted: readonly string[] = [], hidden = '', contexts: Record<string, string> = {}): AuditDetailModel {
  const m: Record<string, unknown> = { ...(isObj(meta) ? meta : {}) };
  for (const key of redacted) m[key] = hidden;
  const rows = 'before' in m || 'after' in m ? beforeAfterRows(m.before, m.after) : [];
  const changes: AuditRow[] = Array.isArray(m.changes)
    ? (m.changes as unknown[]).filter(isObj).map((c) => ({ label: formatValue(c.path), before: formatValue(c.before), after: formatValue(c.after) }))
    : [];
  const skip = new Set(['before', 'after', 'changes', 'truncated']);
  const facts = Object.entries(m)
    .filter(([k]) => !skip.has(k) && !SECRET.test(k))
    .map(([label, value]) => {
      const text = formatValue(value);
      return { label, value: label === 'context' ? (contexts[text] ?? text) : text };
    });
  return { rows, changes, facts, truncated: m.truncated === true };
}
