/**
 * Pure helpers of the request and review screens: the caller's units, the request timeline (D4: open,
 * building, in review, approved, published) and the plain-language list of what a version changes.
 */
import type { AudienceRow, FormRequest } from '../builder/api';
import { lockedViewers, rowsToTicks, withLocked, ZONE_LEADERS } from '../builder/ticks';
import type { DiffEntry } from './api';

export type MyUnit = { key: string; name: string; kind: string };

/** The departments and offices the account holds a current posting in, once each (D40). */
export function myUnits(user: { all_postings?: { unit: { key: string; name: string; kind: string } | null }[] } | null | undefined): MyUnit[] {
  const seen = new Map<string, MyUnit>();
  for (const p of user?.all_postings ?? []) {
    if (p.unit && !seen.has(p.unit.key)) seen.set(p.unit.key, { key: p.unit.key, name: p.unit.name, kind: p.unit.kind });
  }
  return [...seen.values()];
}

export const STEPS = ['open', 'building', 'in_review', 'approved', 'published'] as const;
export type Step = (typeof STEPS)[number];
export type StepState = 'done' | 'current' | 'todo';

/** The five steps with where the request is. A side exit (declined, withdrawn) leaves every step `todo` and is shown on its own. */
export function timeline(status: FormRequest['status']): { step: Step; state: StepState }[] {
  const at = STEPS.indexOf(status as Step);
  return STEPS.map((step, i) => ({ step, state: at < 0 ? 'todo' : i < at ? 'done' : i === at ? 'current' : 'todo' }));
}

export const isClosed = (status: FormRequest['status']) => ['declined', 'withdrawn', 'published'].includes(status);

/** Scans may be added or removed only while the IT admin has not started on the request (API_CONTRACT: open or building to add, open to remove). */
export const canAddScans = (status: FormRequest['status']) => status === 'open' || status === 'building';

// ---- the change list ---------------------------------------------------------------------------------------

export type ChangeLine = {
  kind: DiffEntry['kind'];
  /** Where: `{list: 'sections', id: 'b'}` ... from the outside in. */
  where: { list: string; id: string }[];
  /** The property, `label.en` or `calc`; empty when a whole item was added or removed. */
  property: string;
  before: string;
  after: string;
};

/** A value in words: text as it is; an item as its label or its key and type; a list by its size. Never raw JSON of a whole item. */
export function show(v: unknown): string {
  if (v === null || v === undefined) return '';
  if (typeof v === 'string') return v;
  if (typeof v === 'number' || typeof v === 'boolean') return String(v);
  if (Array.isArray(v)) return `${v.length}`;
  const o = v as Record<string, unknown>;
  // A label as the definition holds it: {en, lg}.
  if (typeof o.en === 'string' && o.key === undefined) return o.en !== '' ? o.en : typeof o.lg === 'string' ? o.lg : '';
  const text = (x: unknown) => (typeof x === 'string' ? x : typeof (x as { en?: unknown } | null)?.en === 'string' ? ((x as { en: string }).en) : '');
  const named = text(o.label) || text(o.title) || (typeof o.key === 'string' ? o.key : '');
  if (named === '') return '…';
  return typeof o.type === 'string' ? `${named} (${o.type})` : typeof o.layout === 'string' ? `${named} (${o.layout})` : named;
}

/** `sections[b].fields[b2].label.en` -> where [sections b, fields b2], property `label.en`. */
export function changeLine(d: DiffEntry): ChangeLine {
  const where: { list: string; id: string }[] = [];
  const rest: string[] = [];
  for (const token of d.path.split('.')) {
    const m = token.match(/^([a-z_]+)\[([^\]]*)\]$/i);
    if (m && rest.length === 0) where.push({ list: m[1], id: m[2] });
    else rest.push(token);
  }
  return { kind: d.kind, where, property: rest.join('.'), before: show(d.before), after: show(d.after) };
}

export function changeLines(diff: readonly DiffEntry[]): ChangeLine[] {
  return diff.map(changeLine);
}

// ---- who receives and sees a version (D27) ------------------------------------------------------------------

const uniq = (names: (string | null | undefined)[]) => names.filter((n): n is string => !!n).filter((v, i, a) => a.indexOf(v) === i);

/** Names of the units of some tick rows, once each; the zone leaders by the given word. */
export function audienceNames(rows: readonly AudienceRow[], zoneLeaders: string): string[] {
  return uniq(rows.map((r) => (r.audience === 'zone_leaders' ? zoneLeaders : r.unit ?? r.unit_key)));
}

/**
 * Who sees the form: the ticked viewers plus, always, the owner and every unit it is sent to (the Settings
 * tab shows them ticked and locked, and the server adds them). Never "nobody" for a form with an owner.
 */
export function seenByNames(
  lists: { recipients: readonly AudienceRow[]; viewers: readonly AudienceRow[] },
  owner: { key: string | null | undefined; name?: string | null },
  zoneLeaders: string,
): string[] {
  const names = new Map<string, string>();
  for (const r of [...lists.recipients, ...lists.viewers]) {
    if (r.audience === 'zone_leaders') names.set(ZONE_LEADERS, zoneLeaders);
    else if (r.unit_key) names.set(r.unit_key, r.unit ?? r.unit_key);
  }
  if (owner.key) names.set(owner.key, owner.name ?? names.get(owner.key) ?? owner.key);
  const keys = withLocked(rowsToTicks(lists.viewers).form, lockedViewers(owner.key, rowsToTicks(lists.recipients)));
  // A section's own list also names viewers; they are part of "who sees some of it".
  const sectionKeys = Object.values(rowsToTicks(lists.viewers).sections).flat();
  return uniq([...keys, ...sectionKeys].map((k) => names.get(k) ?? k));
}

// ---- the change list in words (design 4.3) ------------------------------------------------------------------

/** `label.en` -> {key: 'label', locale: 'en'}; `calc` -> {key: 'calc'}; deeper paths keep their tail. */
export function splitProperty(property: string): { key: string; locale?: 'en' | 'lg'; rest: string } {
  const parts = property.split('.').filter(Boolean);
  const key = parts[0] ?? '';
  const tail = parts.slice(1);
  const last = tail[tail.length - 1];
  if (last === 'en' || last === 'lg') return { key, locale: last, rest: tail.slice(0, -1).join('.') };
  return { key, rest: tail.join('.') };
}

/** A change to the giving marker (D2): it decides who may see members' giving by name, so the owner is told plainly. */
export function givingMarkerChange(line: Pick<ChangeLine, 'property' | 'kind' | 'before' | 'after'>): 'removed' | 'changed' | null {
  if (line.property !== 'personal_data') return null;
  if (line.kind === 'removed' || (line.kind === 'changed' && line.after !== 'giving')) return 'removed';
  return 'changed';
}
