/**
 * My Reports of a department and the compiled reports (L197, L199), pure: the filters and their defaults, the
 * queries they send, the roster rules, the zone summaries offered and the request preset.
 */

import { formName } from '../../lib/formName';
import type { Waiver } from './waive';

/** `late` is offered to officers only (L225.3). */
export type ReportStatusFilter = '' | 'submitted' | 'not_submitted' | 'late';

/** The department choice "All departments" (L225.1): neither a unit nor a department is sent. Officers only. */
export const ALL_DEPARTMENTS = '*';

/**
 * `span` is '' (the whole year), 'q1' to 'q4' or 'm1' to 'm12'. `department` '' means the caller's own units:
 * `unit=mine`, or for an officer `unit=received` ("My office").
 */
export type DeptFilters = { department: string; year: number; span: string; status: ReportStatusFilter; zone?: number; form: string };

/** Own unit, this year, this quarter (the roster's own default window), every status. */
export function defaultDeptFilters(today: { year: number; month: number }): DeptFilters {
  return { department: '', year: today.year, span: `q${Math.ceil(today.month / 3)}`, status: '', form: '' };
}

const pad = (n: number) => String(n).padStart(2, '0');

/** The window parameters of a filter: `quarter`, `month` or `year`, never two (the server refuses month with quarter). */
export function windowParams(f: Pick<DeptFilters, 'year' | 'span'>): Record<string, string> {
  const q = /^q([1-4])$/.exec(f.span);
  if (q) return { quarter: `${f.year}-Q${q[1]}` };
  const m = /^m(\d{1,2})$/.exec(f.span);
  if (m && Number(m[1]) >= 1 && Number(m[1]) <= 12) return { month: `${f.year}-${pad(Number(m[1]))}` };
  return { year: String(f.year) };
}

export type OwnUnit = 'mine' | 'received';

function rosterQuery(f: DeptFilters, own: OwnUnit): string {
  const p = new URLSearchParams(f.department === ALL_DEPARTMENTS ? {} : f.department ? { department: f.department } : { unit: own });
  for (const [k, v] of Object.entries(windowParams(f))) p.set(k, v);
  if (f.zone) p.set('zone', String(f.zone));
  if (f.status === 'submitted') p.set('status', 'sent,late');
  if (f.status === 'not_submitted') p.set('status', 'not_submitted,not_due');
  if (f.status === 'late') p.set('status', 'late');
  return p.toString();
}

/** `GET /submissions/roster?…` */
export const rosterPath = (f: DeptFilters, own: OwnUnit = 'mine'): string => `submissions/roster?${rosterQuery(f, own)}`;

/** `GET /submissions/roster.xlsx` with the same query, or null for late only: the file would show lateness (D53). */
export const rosterExportPath = (f: DeptFilters, own: OwnUnit): string | null =>
  f.status === 'late' ? null : `submissions/roster.xlsx?${rosterQuery(f, own)}`;

/** Departments to choose from: those of the readable forms, by name. The own unit is the first, fixed choice. */
export function departmentChoices(forms: readonly { department: string | null; department_key?: string | null }[]): { value: string; label: string }[] {
  const map = new Map<string, string>();
  for (const f of forms) if (f.department_key) map.set(f.department_key, f.department ?? f.department_key);
  return [...map.entries()].map(([value, label]) => ({ value, label })).sort((a, b) => a.label.localeCompare(b.label));
}

// ---- the roster -------------------------------------------------------------------------------------------

export type EntryStatus = 'sent' | 'late' | 'not_submitted' | 'not_due';

export type RosterCounts = {
  expected: number; sent: number; late: number; not_submitted: number; not_due: number;
  /** L230.1: waived entries are in none of the others; `returned` ones are inside not_submitted or not_due. */
  waived?: number;
  returned?: number;
};

export type RosterEntry = {
  /** `id` is what `POST /waivers` takes. */
  form: { id?: number; key: string; title: string };
  period: { id: number; label: string; due_on: string; ends_on?: string };
  status: EntryStatus;
  returned: boolean;
  submission_id: number | null;
  /** L225.5: whether the caller may waive (or undo the waiver of) this entry, and the waiver if there is one. */
  can_waive?: boolean;
  waiver?: Waiver | null;
};

export type RosterZone = {
  id: number;
  code: string;
  name: string;
  type: 'zone' | 'station' | string;
  counts: RosterCounts;
  /** Zone-level reports of the zone. */
  forms: RosterEntry[];
  districts: { id: number; name: string; counts: RosterCounts; forms: RosterEntry[] }[];
};

export type Roster = {
  window: { kind: 'month' | 'quarter' | 'year'; from: string; to: string; label: string };
  forms: { id?: number; key: string; title: string; cycle: string; department: { key: string; name: string } | null }[];
  zones: RosterZone[];
  totals: RosterCounts;
};

/** The pill of an entry: the words are the app's (never printed, D53). A returned report is named as such. */
export function entryPill(e: Pick<RosterEntry, 'status' | 'returned' | 'waiver'>): { tone: 'good' | 'warn' | 'bad' | 'draft'; key: string } {
  if (e.waiver) return { tone: 'draft', key: 'reports.entry_waived' };
  if (e.returned) return { tone: 'warn', key: 'reports.entry_returned' };
  if (e.status === 'sent') return { tone: 'good', key: 'reports.entry_sent' };
  if (e.status === 'late') return { tone: 'warn', key: 'reports.entry_late' };
  if (e.status === 'not_submitted') return { tone: 'bad', key: 'reports.entry_not_submitted' };
  return { tone: 'draft', key: 'reports.entry_not_due' };
}

/** Counts of the entries, on-time and late both being "submitted". */
export const sentOf = (c: RosterCounts): number => c.sent + c.late;

/**
 * The roster narrowed to one form (the screen's form filter; the server has no `form` on the roster). Counts are
 * worked out from the entries shown, and districts and zones left with none drop out.
 */
export function forForm(zones: readonly RosterZone[], formKey: string): RosterZone[] {
  if (!formKey) return [...zones];
  // L230.1: the server's rule, when the app counts.
  const count = (entries: RosterEntry[]): RosterCounts => {
    const c: RosterCounts = { expected: 0, sent: 0, late: 0, not_submitted: 0, not_due: 0 };
    for (const e of entries) {
      if (e.waiver) { c.waived = (c.waived ?? 0) + 1; continue; }
      c.expected += 1;
      c[e.status] += 1;
      if (e.returned && (e.status === 'not_submitted' || e.status === 'not_due')) c.returned = (c.returned ?? 0) + 1;
    }
    return c;
  };
  const out: RosterZone[] = [];
  for (const z of zones) {
    const forms = z.forms.filter((e) => e.form.key === formKey);
    const districts = z.districts
      .map((d) => ({ ...d, forms: d.forms.filter((e) => e.form.key === formKey) }))
      .filter((d) => d.forms.length > 0)
      .map((d) => ({ ...d, counts: count(d.forms) }));
    if (forms.length || districts.length) out.push({ ...z, forms, districts, counts: count([...forms, ...districts.flatMap((d) => d.forms)]) });
  }
  return out;
}

export type SummaryOffer = { formKey: string; title: string; periodId: number; periodLabel: string };

/** The zone summaries of a chosen zone: one per form and period that has an entry there, by title then period. */
export function zoneSummaries(zones: readonly RosterZone[], zoneId: number | undefined): SummaryOffer[] {
  const zone = zones.find((z) => z.id === zoneId);
  if (!zone) return [];
  const map = new Map<string, SummaryOffer>();
  for (const e of [...zone.forms, ...zone.districts.flatMap((d) => d.forms)]) {
    map.set(`${e.form.key}|${e.period.id}`, { formKey: e.form.key, title: formName(e.form), periodId: e.period.id, periodLabel: e.period.label });
  }
  return [...map.values()].sort((a, b) => a.title.localeCompare(b.title) || a.periodId - b.periodId);
}

// ---- compiled reports (zone summary and Union report) ---------------------------------------------------

export type CompiledTarget = { formKey: string; periodId: number; zone?: number; locale?: string };

export function compiledPath(t: CompiledTarget, format?: 'pdf' | 'xlsx'): string {
  const p = new URLSearchParams();
  if (t.zone) p.set('zone', String(t.zone));
  if (t.locale) p.set('locale', t.locale);
  const qs = p.toString();
  return `forms/${t.formKey}/periods/${t.periodId}/compiled${format ? `.${format}` : ''}${qs ? `?${qs}` : ''}`;
}

/** `<form key>-<period label>[-<zone code>].pdf|.xlsx`, as the server names them. */
export function compiledFileName(formKey: string, periodLabel: string, format: 'pdf' | 'xlsx', zoneCode?: string | null): string {
  return `${[formKey, periodLabel, zoneCode].filter(Boolean).join('-')}.${format}`;
}

/** The forms the Union report offers: the department's own (every one for someone outside a department), never church level. */
export function compilableForms<T extends { owned?: boolean; subject_level: string }>(forms: readonly T[], everyForm: boolean): T[] {
  return forms.filter((f) => f.subject_level !== 'church' && (everyForm || f.owned));
}

export type CompiledDistrict = {
  zone: { id: number; name: string; type: string };
  district: { id: number; name: string } | null;
  status: 'sent' | 'not_submitted' | 'not_due';
  submission_id: number | null;
};

export function districtStatusKey(s: CompiledDistrict['status']): string {
  return s === 'sent' ? 'reports.entry_sent' : s === 'not_due' ? 'reports.entry_not_due' : 'reports.entry_not_submitted';
}

// ---- the request preset (L199) ----------------------------------------------------------------------------

/** "Request a new form or a change": change plus the chosen form, else new. */
export function requestHref(formKey: string | undefined | null): string {
  return formKey
    ? `/(app)/requests/forms/new?kind=change&form=${encodeURIComponent(formKey)}`
    : '/(app)/requests/forms/new?kind=new';
}

export type RequestPreset = { kind: 'new' | 'change' | 'retire' | 'settings'; formKey: string | null };

/** What the request screen reads from the URL; anything unknown is left at "new". */
export function requestPreset(params: { kind?: string | string[]; form?: string | string[] }): RequestPreset {
  const one = (v: string | string[] | undefined) => (Array.isArray(v) ? v[0] : v);
  const kind = (['new', 'change', 'retire', 'settings'] as const).find((k) => k === one(params.kind)) ?? 'new';
  const formKey = kind === 'new' ? null : one(params.form) || null;
  return { kind, formKey };
}

/** L203.3: "Draft" is a status choice only for someone who may fill a report: a fill permission, or a delegation. */
export function mayFill(user: { permissions?: string[]; roles?: string[] } | null | undefined): boolean {
  return (user?.permissions ?? []).some((p) => p.startsWith('reports.fill.')) || (user?.roles ?? []).includes('delegated_user');
}

/** A station's row says so, unless its name already does. */
export function zoneHeading(name: string, type: string | undefined, stationWord: string): string {
  return type === 'station' && !name.toLowerCase().includes(stationWord.toLowerCase()) ? `${name} · ${stationWord}` : name;
}
