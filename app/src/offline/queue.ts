import { ownKey } from './owner';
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
};

/** The signed-in person's queue (L206): nobody else's is ever read or written. */
const keyFor = (submissionId: number) => ownKey(`queue:${submissionId}`);

export async function getQueue(submissionId: number): Promise<QueuedBatch[]> {
  const key = keyFor(submissionId);
  return key === null ? [] : (await storage.get<QueuedBatch[]>(key)) ?? [];
}

/** Merge a failed save attempt into the queue (paths are unioned per batch). */
export async function enqueue(submissionId: number, batch: Omit<QueuedBatch, 'queued_at'>): Promise<QueuedBatch[]> {
  const key = keyFor(submissionId);
  if (key === null) return [];
  const queue = await getQueue(submissionId);
  const last = queue[queue.length - 1];
  if (last && last.base_version === batch.base_version && last.form_version === batch.form_version) {
    // Same base — fold into the tail batch so the queue stays compact.
    last.paths = [...new Set([...last.paths, ...batch.paths])];
    for (const p of batch.paths) {
      if (p in batch.values) last.values[p] = batch.values[p];
      else delete last.values[p];
    }
    last.na_flags = batch.na_flags || last.na_flags ? { ...last.na_flags, ...batch.na_flags } : undefined;
    last.queued_at = new Date().toISOString();
  } else {
    queue.push({ ...batch, queued_at: new Date().toISOString() });
  }
  await storage.set(key, queue);
  return queue;
}

export async function clearQueue(submissionId: number): Promise<void> {
  const key = keyFor(submissionId);
  if (key !== null) await storage.remove(key);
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
      else delete values[p];
    }
  }
  return { paths, values, na_flags: naFlags, base_version: base, form_version: formVersion };
}
