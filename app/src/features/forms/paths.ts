/**
 * Dot-path addressing for the shared-draft save protocol (PUT submissions changed_paths).
 * `a.a1`, `stats.church_12.4a`, `media.0.organisation`. A listed path absent from the
 * payload removes that node — the row-delete mechanism for repeating tables.
 */
import type { Answers } from './types';

export function readPath(data: Answers, path: string): { found: boolean; value: unknown } {
  let node: unknown = data;
  for (const segment of path.split('.')) {
    if (node === null || typeof node !== 'object' || !(segment in (node as Record<string, unknown>))) {
      return { found: false, value: null };
    }
    node = (node as Record<string, unknown>)[segment];
  }
  return { found: true, value: node };
}

export function writePath(data: Answers, path: string, value: unknown): Answers {
  const segments = path.split('.');
  const leaf = segments.pop()!;
  let node = data;
  for (const segment of segments) {
    const next = node[segment];
    if (next === null || typeof next !== 'object') node[segment] = {};
    node = node[segment];
  }
  node[leaf] = value;
  return data;
}

export function removePath(data: Answers, path: string): Answers {
  const segments = path.split('.');
  const leaf = segments.pop()!;
  let node: Record<string, unknown> = data;
  for (const segment of segments) {
    const next = node[segment];
    if (next === null || typeof next !== 'object') return data;
    node = next as Record<string, unknown>;
  }
  if (Array.isArray(node)) node.splice(Number(leaf), 1);
  else delete node[leaf];
  return data;
}

function isPlainObject(v: unknown): v is Record<string, unknown> {
  return v !== null && typeof v === 'object' && !Array.isArray(v);
}

function equal(a: unknown, b: unknown): boolean {
  if (a === b) return true;
  // Treat "2" from a text input and stored 2 as the same value.
  if (a != null && b != null && String(a) === String(b) && (typeof a === 'number' || typeof b === 'number')) return true;
  if (a == null && b == null) return true;
  return false;
}

/**
 * Leaf-level diff of two answers documents → the changed_paths the server understands.
 * When a whole node appears/disappears (e.g. a repeating row), the path points at the node
 * itself so the server can write or remove it in one step.
 */
export function diffPaths(prev: Answers, next: Answers, prefix = ''): string[] {
  const paths: string[] = [];
  const keys = new Set([...Object.keys(prev ?? {}), ...Object.keys(next ?? {})]);
  for (const key of keys) {
    if (key === '_meta') continue; // server-owned
    const path = prefix ? `${prefix}.${key}` : key;
    const before = prev?.[key];
    const after = next?.[key];
    if (equal(before, after)) continue;
    if (isPlainObject(before) && isPlainObject(after)) {
      paths.push(...diffPaths(before, after, path));
    } else if (Array.isArray(before) && Array.isArray(after)) {
      const max = Math.max(before.length, after.length);
      for (let i = 0; i < max; i++) {
        const p = `${path}.${i}`;
        if (equal(before[i], after[i])) continue;
        if (isPlainObject(before[i]) && isPlainObject(after[i])) {
          paths.push(...diffPaths(before[i], after[i], p));
        } else {
          paths.push(p);
        }
      }
    } else if (before === undefined || after === undefined || !equal(before, after)) {
      paths.push(path);
    }
  }
  return paths;
}
