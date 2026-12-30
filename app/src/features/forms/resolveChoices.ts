/** What the user's answers to the conflict dialog do to the screen, and what is then to be sent (D66, L335). */
import { overlaps } from './afterSave';
import type { ConflictChoice, DraftConflict } from './ConflictModal';
import { isMarkConflict, keepsTheirsMasked, resolveMarkConflict } from './markConflicts';
import { readPath, removePath, writePath } from './paths';
import type { Answers } from './types';

export function resolveChoices(input: {
  conflicts: DraftConflict[];
  choices: Record<string, ConflictChoice>;
  answers: Answers;
  /** The latest copy from the server: what "theirs" holds, which may be newer than the refusal's. */
  latest: Answers | null;
  marks: Record<string, boolean>;
  touched: Record<string, boolean>;
  changed: string[];
}): { answers: Answers; marks: Record<string, boolean>; touched: Record<string, boolean>; changed: string[]; resolved: string[] } {
  const { conflicts, choices, latest } = input;
  const answers: Answers = JSON.parse(JSON.stringify(input.answers));
  let { marks, touched } = input;
  const paths: string[] = [];
  const resolved: string[] = [];
  for (const c of conflicts) {
    const choice = choices[c.path] ?? 'mine';
    if (isMarkConflict(c)) {
      const r = resolveMarkConflict(c, choice, readPath(answers, c.value_path).value);
      marks = { ...marks, [r.key]: r.mark };
      touched = { ...touched, [r.key]: r.mark };
      if (r.skipValue) { /* their value is masked: leave ours as it is, nothing is sent for it */ }
      else if (r.mark || r.value === undefined || r.value === null) removePath(answers, r.valuePath);
      else writePath(answers, r.valuePath, r.value);
      paths.push(...r.paths);
      resolved.push(...r.resolved);
      continue;
    }
    const theirs = latest ? readPath(latest, c.path) : { found: false, value: undefined };
    if (c.reason === 'row_removed') {
      // "Theirs" leaves the row removed; "mine" sends it again as a whole row.
      if (choice === 'theirs') {
        removePath(answers, c.path);
        continue;
      }
    } else if (keepsTheirsMasked(c, choice)) {
      // Their value is masked from this caller: take nothing, send nothing for the path; the next poll brings theirs.
      if (theirs.found) writePath(answers, c.path, theirs.value);
      continue;
    } else if (choice === 'theirs') {
      if (theirs.found) writePath(answers, c.path, theirs.value);
      else removePath(answers, c.path);
    }
    paths.push(c.path);
    resolved.push(c.path);
  }
  // What was typed beside the conflicts is still waiting (L334.7).
  const decided = conflicts.flatMap((c) => (isMarkConflict(c) ? [c.path, c.value_path] : [c.path]));
  const changed = [...new Set([...input.changed.filter((p) => !decided.some((d) => overlaps(p, d))), ...paths])];
  return { answers, marks, touched, changed, resolved };
}
