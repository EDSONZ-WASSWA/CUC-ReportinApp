/** Reporting policies (L248.1, L256.15, D33–D35), pure. */
export const CYCLES = ['weekly', 'monthly', 'quarterly', 'biannual', 'annual'] as const;
export type Cycle = (typeof CYCLES)[number];

export const SEND_GATES = ['any_time', 'after_period_end', 'after_monthlies', 'after_period_end_and_monthlies'] as const;
export const WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as const;

/** The rules this screen edits; `send_gate_monthly_forms` names the monthly reports the send gate waits for (L261.2). */
export const RULES = ['due_rule', 'reminders', 'send_gate', 'send_gate_monthly_forms', 'edit_window_hours'] as const;
export type Rule = (typeof RULES)[number];

export type Approval = { by: string; reference: string; on: string };

export type PolicyRow = {
  id: number;
  scope: 'cycle' | 'form';
  cycle: string | null;
  form: string | null;
  key: string;
  value: unknown;
  effective_from: string;
  note: string | null;
  approval?: Approval | null;
};

export type PolicyDefaults = Record<string, unknown>;
export type Policies = { data: PolicyRow[]; defaults: PolicyDefaults };

export type Target = { scope: 'cycle'; cycle: Cycle } | { scope: 'form'; form: string; cycle: string };

type Reminders = { start_days_before: number; every_days: number; continue_days_after: number; weekdays: string[] | null; enabled?: boolean };

export function defaultOf(defaults: PolicyDefaults, rule: Rule, cycle: string): unknown {
  if (rule === 'send_gate') return (defaults.send_gate as Record<string, string> | undefined)?.[cycle] ?? 'any_time';
  if (rule === 'reminders' && cycle === 'weekly') return defaults['reminders.weekly'];
  return defaults[rule];
}

const rowsOf = (rows: PolicyRow[], target: Target, rule: Rule): PolicyRow[] =>
  rows
    .filter((r) => r.key === rule && (target.scope === 'cycle' ? r.scope === 'cycle' && r.cycle === target.cycle : r.scope === 'form' && r.form === target.form))
    .sort((a, b) => (a.effective_from < b.effective_from ? 1 : a.effective_from > b.effective_from ? -1 : b.id - a.id));

export type InForce = { value: unknown; row: PolicyRow | null; from: 'form' | 'cycle' | 'default' };

/** As the server resolves it: the form's own row, else the cycle's, else the default; the latest on or before `today`. */
export function inForce(policies: Policies, target: Target, rule: Rule, today: string): InForce {
  const at = (t: Target) => rowsOf(policies.data, t, rule).find((r) => r.effective_from <= today);
  const own = target.scope === 'form' ? at(target) : undefined;
  if (own) return { value: own.value, row: own, from: 'form' };
  const cycle = at({ scope: 'cycle', cycle: target.cycle as Cycle });
  if (cycle) return { value: cycle.value, row: cycle, from: 'cycle' };
  return { value: defaultOf(policies.defaults, rule, target.cycle), row: null, from: 'default' };
}

/** Saved changes that have not started yet, soonest first. */
export const pendingRows = (policies: Policies, target: Target, rule: Rule, today: string): PolicyRow[] =>
  rowsOf(policies.data, target, rule).filter((r) => r.effective_from > today).reverse();

export type Draft = { days: string; start: string; every: string; after: string; weekdays: string[]; enabled: boolean; gate: string; hours: string; forms: string[] };

export function draftOf(rule: Rule, value: unknown): Draft {
  const d: Draft = { days: '', start: '', every: '1', after: '', weekdays: [], enabled: true, gate: 'any_time', hours: '', forms: [] };
  if (rule === 'due_rule') d.days = String((value as { days?: number } | null)?.days ?? '');
  if (rule === 'reminders') {
    const r = (value ?? {}) as Partial<Reminders>;
    d.start = String(r.start_days_before ?? '');
    d.every = String(r.every_days ?? 1);
    d.after = String(r.continue_days_after ?? '');
    d.weekdays = r.weekdays ?? [];
    d.enabled = r.enabled !== false;
  }
  if (rule === 'send_gate') d.gate = String(value ?? 'any_time');
  if (rule === 'edit_window_hours') d.hours = String(value ?? '');
  if (rule === 'send_gate_monthly_forms') d.forms = Array.isArray(value) ? value.filter((v): v is string => typeof v === 'string') : [];
  return d;
}

const whole = (text: string, min: number, max: number): number | null => {
  const v = text.trim();
  if (!/^\d+$/.test(v)) return null;
  const n = Number(v);
  return n >= min && n <= max ? n : null;
};

/** The value `PUT` sends, within the server's limits; null while the boxes do not make one. */
export function valueOf(rule: Rule, d: Draft): unknown {
  if (rule === 'due_rule') {
    const days = whole(d.days, 0, 120);
    return days === null ? null : { type: 'days_after_end', days };
  }
  if (rule === 'send_gate') return (SEND_GATES as readonly string[]).includes(d.gate) ? d.gate : null;
  if (rule === 'edit_window_hours') return whole(d.hours, 0, 720);
  // An empty list is a rule too: no monthly report is waited for.
  if (rule === 'send_gate_monthly_forms') return [...d.forms].sort();
  const start = whole(d.start, 0, 366);
  const every = whole(d.every, 1, 366);
  const after = whole(d.after, 0, 366);
  if (start === null || every === null || after === null) return null;
  const weekdays = WEEKDAYS.filter((w) => d.weekdays.includes(w));
  return { start_days_before: start, every_days: every, continue_days_after: after, weekdays: weekdays.length ? weekdays : null, enabled: d.enabled };
}

export const EMPTY_APPROVAL: Approval = { by: '', reference: '', on: '' };

/** By 2–200, reference 1–100, a date on or before today (L256.15). */
export function approvalReady(a: Approval, today: string): boolean {
  const by = a.by.trim();
  const reference = a.reference.trim();
  return by.length >= 2 && by.length <= 200 && reference.length >= 1 && reference.length <= 100 && /^\d{4}-\d{2}-\d{2}$/.test(a.on) && a.on <= today;
}

export const approvalBody = (a: Approval): Approval => ({ by: a.by.trim(), reference: a.reference.trim(), on: a.on });

export type Preview = { effective_from: string; periods: { id: number; label: string }[]; forms: string[] };

/** The body `PUT` and the preview share; the preview needs no approval. */
export const policyBody = (target: Target, rule: Rule, value: unknown) =>
  target.scope === 'cycle' ? { scope: 'cycle', cycle: target.cycle, key: rule, value } : { scope: 'form', form_key: target.form, key: rule, value };
