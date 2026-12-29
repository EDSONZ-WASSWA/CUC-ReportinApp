/**
 * Roll-up figures (L307.4): for a live church the server fills a `rollup` field from the confirmed weekly treasury
 * reports and marks it in `rollups` by answer path. The app shows that figure read only, never types over it, and
 * says so when a different figure was in the report before.
 */
import { readPath, writePath } from './paths';
import type { Answers, FieldDef, Submission } from './types';

export type Rollups = NonNullable<Submission['rollups']>;
export type RollupMeta = Rollups[string];

/** The figures that were in the report and are not the weekly reports' figure, by path. */
export type Replaced = Record<string, unknown>;

const empty = (v: unknown): boolean => v === null || v === undefined || v === '';

/**
 * Writes every locked figure into a copy of the answers. Returns the same object when nothing differs.
 * `replaced` holds each figure that was there and is different: it must be shown, never dropped silently.
 */
export function applyRollups(answers: Answers, rollups: Rollups | null | undefined): { answers: Answers; replaced: Replaced } {
  let next = answers;
  const replaced: Replaced = {};
  for (const [path, meta] of Object.entries(rollups ?? {})) {
    if (!meta.locked || empty(meta.value)) continue;
    const value = Number(meta.value);
    const found = readPath(answers, path);
    const current = found.found ? found.value : undefined;
    if (!empty(current) && Number(current) === value) continue;
    if (!empty(current)) replaced[path] = current;
    if (next === answers) next = JSON.parse(JSON.stringify(answers)) as Answers;
    writePath(next, path, value);
  }
  return { answers: next, replaced };
}

/** The paths the person may not send: the server fills them. */
export const lockedPaths = (rollups: Rollups | null | undefined): Set<string> =>
  new Set(Object.entries(rollups ?? {}).filter(([, m]) => m.locked).map(([path]) => path));

/**
 * The Sabbaths behind one church row's figures (L316.3.1), or null when none comes from the weekly reports. Columns of the
 * same part (a month's received and remitted) read the same Sabbaths, so each part is counted once.
 */
export function churchWeeks(rollups: Rollups | null | undefined, prefix: string, columns: readonly FieldDef[]): { confirmed: number; expected: number } | null {
  const parts = new Map<string, RollupMeta>();
  for (const column of columns) {
    const meta = rollups?.[`${prefix}.${column.key}`];
    if (meta?.locked && !empty(meta.value)) parts.set(column.rollup?.part ?? '', meta);
  }
  if (parts.size === 0) return null;
  const all = [...parts.values()];
  return { confirmed: all.reduce((n, m) => n + m.weeks_final, 0), expected: all.reduce((n, m) => n + m.weeks_expected, 0) };
}
