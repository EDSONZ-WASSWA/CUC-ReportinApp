import { getOwner, userKey, userPrefix } from './owner';
import { storage } from './storage';

/**
 * Per-submission offline sync queue. Each entry is one batch of pending edits
 * (dot paths + the values to send). Entries replay in order against
 * PUT submissions/{id} changed_paths when connectivity returns.
 */
export type QueuedBatch = {
  paths: string[];
  /** path → value to write; absent value (missing key) means "delete node". */
  values: Record<string, unknown>;
  na_flags?: Record<string, unknown>;
  base_version: number;
  /** D45, P5R-03: the form version (number) the edits were made against; the server re-keys them when the form moved on. */
  form_version?: number;
  queued_at: string;
  /** When the oldest change in this batch was queued; `queued_at` moves with each merge (L270.6). */
  since?: string;
};

/**
 * One person's queue (L206): the signed-in person's, or `owner`'s for a request they made before someone else
 * signed in (L210.1).
 */
const keyFor = (owner: number | null, rest: string) => (owner === null ? null : userKey(owner, rest));

/** L207.3: queued changes are waiting to be sent, or the server has refused them. */
export type QueueState = 'waiting' | 'refused';
export type QueueStates = Record<number, QueueState>;

const listeners = new Set<() => void>();

export function subscribeQueue(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

export function queueChanged(): void {
  for (const listener of [...listeners]) listener();
}

/** The signed-in person's reports with a queue. */
export async function queueStates(): Promise<QueueStates> {
  const owner = getOwner();
  if (owner === null) return {};
  const keys = await storage.keys();
  const prefix = `${userPrefix(owner)}queue:`;
  return Object.fromEntries(keys.filter((k) => k.startsWith(prefix)).map((k) => {
    const id = k.slice(prefix.length);
    return [Number(id), keys.includes(`${userPrefix(owner)}refused:${id}`) ? 'refused' : 'waiting'];
  }));
}

/** A conflict, a closed edit window or a validation error: any answer that sending again will not change. */
export const isRefusal = (status: number): boolean => status >= 400 && status < 500 && ![401, 408, 426, 429].includes(status);

/** What the refused mark holds: the server's error code and when, for the sync health report (L270.6). */
export const refusedMark = (code: string | undefined): true | { code: string; at: string } =>
  code ? { code, at: new Date().toISOString() } : true;

/** Marks a queued report as refused by the server; nothing to mark without a queue. */
export async function markRefused(submissionId: number, owner: number | null = getOwner(), code?: string): Promise<void> {
  const key = keyFor(owner, `refused:${submissionId}`);
  if (key === null || (await getQueue(submissionId, owner)).length === 0) return;
  await storage.set(key, refusedMark(code));
  queueChanged();
}

export async function getQueue(submissionId: number, owner: number | null = getOwner()): Promise<QueuedBatch[]> {
  const key = keyFor(owner, `queue:${submissionId}`);
  return key === null ? [] : (await storage.get<QueuedBatch[]>(key)) ?? [];
}

/** Merge a failed save attempt into the queue (paths are unioned per batch). */
export async function enqueue(submissionId: number, batch: Omit<QueuedBatch, 'queued_at'>, owner: number | null = getOwner()): Promise<QueuedBatch[]> {
  const key = keyFor(owner, `queue:${submissionId}`);
  if (key === null) return [];
  const queue = await getQueue(submissionId, owner);
  const last = queue[queue.length - 1];
  if (last && last.base_version === batch.base_version && last.form_version === batch.form_version) {
    // Same base — fold into the tail batch so the queue stays compact.
    last.paths = [...new Set([...last.paths, ...batch.paths])];
    for (const p of batch.paths) {
      if (p in batch.values) last.values[p] = batch.values[p];
      else delete last.values[p];
    }
    last.na_flags = batch.na_flags || last.na_flags ? { ...last.na_flags, ...batch.na_flags } : undefined;
    last.since ??= last.queued_at;
    last.queued_at = new Date().toISOString();
  } else {
    const now = new Date().toISOString();
    queue.push({ ...batch, queued_at: now, since: now });
  }
  await storage.set(key, queue);
  queueChanged();
  return queue;
}

export async function clearQueue(submissionId: number, owner: number | null = getOwner()): Promise<void> {
  const key = keyFor(owner, `queue:${submissionId}`);
  if (key === null) return;
  await storage.remove(key);
  await storage.remove(keyFor(owner, `refused:${submissionId}`)!);
  queueChanged();
}

export async function queueLength(submissionId: number): Promise<number> {
  const q = await getQueue(submissionId);
  return q.reduce((n, b) => n + b.paths.length, 0);
}

/**
 * Rebuild one answers document + changed_paths list out of the whole queue —
 * what a replayed PUT sends. Batches apply in order, later writes win.
 */
export function collapseQueue(queue: QueuedBatch[]): { paths: string[]; values: Record<string, unknown>; na_flags?: Record<string, unknown>; base_version: number; form_version?: number } {
  const paths: string[] = [];
  const values: Record<string, unknown> = {};
  let naFlags: Record<string, unknown> | undefined;
  let base = 0;
  // The oldest batch names the form version the queued edits were made on.
  const formVersion = queue.find((b) => b.form_version !== undefined)?.form_version;
  for (const batch of queue) {
    base = batch.base_version || base;
    naFlags = batch.na_flags || naFlags ? { ...naFlags, ...batch.na_flags } : undefined;
    for (const p of batch.paths) {
      if (!paths.includes(p)) paths.push(p);
      if (p in batch.values) values[p] = batch.values[p];
      else {
        // What is removed takes the values queued inside it with it.
        for (const inside of Object.keys(values)) if (inside === p || inside.startsWith(`${p}.`)) delete values[inside];
      }
    }
  }
  return { paths, values, na_flags: naFlags, base_version: base, form_version: formVersion };
}
