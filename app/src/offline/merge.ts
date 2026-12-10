import { readPath, removePath, writePath } from '../features/forms/paths';
import type { Answers } from '../features/forms/types';

/**
 * Merge a freshly polled remote answers doc into the local draft.
 * Paths the user has pending (unsaved) changes on stay local — last-writer
 * conflict resolution is the server's changed_paths apply; everything else
 * takes the remote value. Returns {merged, applied} where applied lists the
 * remote paths actually adopted (for the "Updated by" hint).
 */
export function mergeRemoteAnswers(
  local: Answers,
  remote: Answers,
  pendingPaths: string[],
): { merged: Answers; applied: string[] } {
  const merged: Answers = JSON.parse(JSON.stringify(remote ?? {}));
  const applied: string[] = [];
  const pending = new Set(pendingPaths);

  // 1. Every pending local path wins locally.
  for (const path of pending) {
    const r = readPath(local, path);
    if (!r.found) removePath(merged, path);
    else writePath(merged, path, r.value);
  }

  // 2. Report which remote leaf paths differ from local for untouched paths.
  collectLeaves(remote, '', (path, rv) => {
    if (pending.has(path)) return;
    const lv = readPath(local, path);
    if (JSON.stringify(lv.found ? lv.value : undefined) !== JSON.stringify(rv)) applied.push(path);
  });

  return { merged, applied };
}

function collectLeaves(node: unknown, prefix: string, visit: (path: string, value: unknown) => void) {
  if (prefix === '_meta' || prefix.startsWith('_meta.')) return;
  if (node !== null && typeof node === 'object' && !Array.isArray(node)) {
    for (const [k, v] of Object.entries(node as Record<string, unknown>)) {
      collectLeaves(v, prefix ? `${prefix}.${k}` : k, visit);
    }
    return;
  }
  visit(prefix, node);
}
