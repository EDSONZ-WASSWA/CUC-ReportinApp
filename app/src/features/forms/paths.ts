/**
 * Dot-path addressing for the shared-draft save protocol (PUT submissions changed_paths).
 * `a.a1`, `stats.church_12.4a`. A row of a repeating table is named by its id (L335): `cash_book.~k3x9m2p7qa.fund_tithe`,
 * `cash_book.~k3x9m2p7qa`. A listed path absent from the payload removes that node — the row-delete mechanism.
 */
import type { Answers } from './types';

type Node = Record<string, unknown>;

const isRowOf = (segment: string) => (row: unknown) => !!row && typeof row === 'object' && `~${(row as Node)._row}` === segment;

/** The key of a segment in its container: in a list, `~id` is the place of that row, or -1. */
function keyIn(node: unknown, segment: string): string | number {
  return Array.isArray(node) && segment.startsWith('~') ? node.findIndex(isRowOf(segment)) : segment;
}

export function readPath(data: Answers, path: string): { found: boolean; value: unknown } {
  let node: unknown = data;
  for (const segment of path.split('.')) {
    if (node === null || typeof node !== 'object') return { found: false, value: null };
    const key = keyIn(node, segment);
    if (!(key in (node as Node))) return { found: false, value: null };
    node = (node as Node)[key];
  }
  return { found: true, value: node };
}

export function writePath(data: Answers, path: string, value: unknown): Answers {
  const segments = path.split('.');
  const leaf = segments.pop()!;
  let node = data as Node;
  segments.forEach((segment, i) => {
    let key = keyIn(node, segment);
    // A row the table does not hold is added at the end.
    if (key === -1) key = (node as unknown as unknown[]).push({ _row: segment.slice(1) }) - 1;
    const next = node[key];
    if (next === null || typeof next !== 'object') node[key] = (segments[i + 1] ?? leaf).startsWith('~') ? [] : {};
    node = node[key] as Node;
  });
  const key = keyIn(node, leaf);
  if (key === -1) (node as unknown as unknown[]).push(value);
  else node[key] = value;
  return data;
}

export function removePath(data: Answers, path: string): Answers {
  const segments = path.split('.');
  const leaf = segments.pop()!;
  let node: unknown = data;
  for (const segment of segments) {
    const next = (node as Node)[keyIn(node, segment)];
    if (next === null || typeof next !== 'object') return data;
    node = next;
  }
  const key = keyIn(node, leaf);
  if (key === -1) return data;
  if (Array.isArray(node)) node.splice(Number(key), 1);
  else delete (node as Node)[key];
  return data;
}

function isPlainObject(v: unknown): v is Record<string, unknown> {
  return v !== null && typeof v === 'object' && !Array.isArray(v);
}

/** A list of rows (a repeating table); a choice list holds no objects. */
const isRows = (v: unknown) => Array.isArray(v) && v.some(isPlainObject);
const allNamed = (v: unknown) => v === undefined || (Array.isArray(v) && v.every((row) => isPlainObject(row) && typeof row._row === 'string'));

/** A table whose rows have no id: a copy from before rows were named, to be replaced by the server's (L337). */
export function hasUnnamedRows(node: unknown): boolean {
  if (Array.isArray(node)) return node.some((row) => isPlainObject(row) && typeof row._row !== 'string');
  return isPlainObject(node) && Object.entries(node).some(([key, value]) => key !== '_meta' && hasUnnamedRows(value));
}

function equal(a: unknown, b: unknown): boolean {
  // L335: `''`, null and absent are the same value.
  const left = a === '' ? null : a;
  const right = b === '' ? null : b;
  if (left === right) return true;
  // Treat "2" from a text input and stored 2 as the same value.
  if (left != null && right != null && String(left) === String(right) && (typeof left === 'number' || typeof right === 'number')) return true;
  return left == null && right == null;
}

/**
 * Leaf-level diff of two answers documents → the changed_paths the server understands.
 * When a whole node appears/disappears the path points at the node itself, so the server can write or remove it in one
 * step. Rows are compared by id, so a row that only moved is not a change.
 */
export function diffPaths(prev: Answers, next: Answers, prefix = ''): string[] {
  const paths: string[] = [];
  const keys = new Set([...Object.keys(prev ?? {}), ...Object.keys(next ?? {})]);
  for (const key of keys) {
    if (key === '_meta' || key === '_row') continue; // server-owned, or the row's name
    const path = prefix ? `${prefix}.${key}` : key;
    const before = prev?.[key];
    const after = next?.[key];
    if (equal(before, after)) continue;
    if (isPlainObject(before) && isPlainObject(after)) {
      paths.push(...diffPaths(before, after, path));
    } else if ((isRows(before) || isRows(after)) && (before === undefined || Array.isArray(before)) && (after === undefined || Array.isArray(after))) {
      if (allNamed(before) && allNamed(after)) paths.push(...diffRows((before ?? []) as Node[], (after ?? []) as Node[], path));
      // A row without an id is never named by its place (L336): the table goes whole.
      else if (!sameUnnamed((before ?? []) as Node[], (after ?? []) as Node[])) paths.push(path);
    } else if (Array.isArray(before) && Array.isArray(after)) {
      const max = Math.max(before.length, after.length);
      for (let i = 0; i < max; i++) {
        const p = `${path}.${i}`;
        if (equal(before[i], after[i])) continue;
        if (isPlainObject(before[i]) && isPlainObject(after[i])) paths.push(...diffPaths(before[i] as Node, after[i] as Node, p));
        else paths.push(p);
      }
    } else {
      paths.push(path);
    }
  }
  return paths;
}

const sameUnnamed = (before: Node[], after: Node[]) =>
  before.length === after.length && before.every((row, i) => diffPaths(row, after[i]!).length === 0);

function diffRows(before: Node[], after: Node[], path: string): string[] {
  const named = (rows: Node[]) => new Map(rows.map((row) => [`~${row._row}`, row]));
  const was = named(before);
  const is = named(after);
  return [...new Set([...was.keys(), ...is.keys()])].flatMap((name) => {
    const a = was.get(name);
    const b = is.get(name);
    return a && b ? diffPaths(a, b, `${path}.${name}`) : [`${path}.${name}`];
  });
}
