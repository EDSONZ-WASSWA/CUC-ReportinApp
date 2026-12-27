/** L206: what one person has stored on this device, pure (no React): unsent changes, wiping, the upgrade move. */
import { userKey, userPrefix } from './owner';
import { collapseQueue, type QueuedBatch } from './queue';
import { storage } from './storage';

/** Set once the items stored before L206 have been given to someone, or may no longer be. */
const ADOPTED_KEY = 'offline:namespaced';
const LEGACY_ITEM = /^offline:(sub:\d+|queue:\d+|my-forms)$/;
const QUEUE_KEY = /^offline:u(\d+):queue:(\d+)$/;

/** The reports with changes not sent yet, of one person. */
export async function queuedIds(userId: number): Promise<number[]> {
  return (await storage.keys()).flatMap((k) => {
    const m = QUEUE_KEY.exec(k);
    return m && Number(m[1]) === userId ? [Number(m[2])] : [];
  });
}

/** How many changes of one person are waiting to be sent. */
export async function unsentCount(userId: number): Promise<number> {
  let n = 0;
  for (const id of await queuedIds(userId)) {
    const queue = (await storage.get<QueuedBatch[]>(userKey(userId, `queue:${id}`))) ?? [];
    n += collapseQueue(queue).paths.length;
  }
  return n;
}

/** The names of those whose unsent changes are waiting on this device (the sign-in note). */
export async function waitingNames(): Promise<string[]> {
  const ids = [...new Set((await storage.keys()).flatMap((k) => QUEUE_KEY.exec(k)?.[1] ?? []).map(Number))];
  const names: string[] = [];
  for (const id of ids) {
    const me = await storage.get<{ name?: string }>(userKey(id, 'me'));
    if (me?.name && (await unsentCount(id)) > 0) names.push(me.name);
  }
  return names;
}

/** The stored `/me` goes; with unsent changes only the name stays, for the sign-in note. */
export async function dropStoredMe(userId: number): Promise<void> {
  const me = await storage.get<{ name?: string }>(userKey(userId, 'me'));
  if (me && (await queuedIds(userId)).length > 0) await storage.set(userKey(userId, 'me'), { id: userId, name: me.name });
  else await storage.remove(userKey(userId, 'me'));
}

/** Signing out: the server data can be fetched again; the queue stays, with the reports it was made on. */
export async function clearServerData(userId: number): Promise<void> {
  const queued = await queuedIds(userId);
  const prefix = userPrefix(userId);
  const keep = new Set(queued.flatMap((id) => [`${prefix}queue:${id}`, `${prefix}sub:${id}`]));
  if (queued.length > 0) keep.add(`${prefix}me`);
  for (const key of await storage.keys()) {
    if (key.startsWith(prefix) && !keep.has(key)) await storage.remove(key);
  }
}

/** A deactivated or rejected account: everything of theirs, the queue included. */
export async function wipeUser(userId: number): Promise<void> {
  for (const key of await storage.keys()) {
    if (key.startsWith(userPrefix(userId))) await storage.remove(key);
  }
}

/** Upgrade: items stored before L206 move under the stored token's user, once. */
export async function adoptLegacy(userId: number): Promise<void> {
  if (await storage.get(ADOPTED_KEY)) return;
  for (const key of await storage.keys()) {
    const m = LEGACY_ITEM.exec(key);
    if (!m) continue;
    await storage.set(userKey(userId, m[1]), await storage.get(key));
    await storage.remove(key);
  }
  // The shared stored user of the first L205 build.
  await storage.remove('offline:me');
  await storage.set(ADOPTED_KEY, true);
}

/** With no stored token the old items are nobody's: they stay untouched and are never moved or sent. */
export const abandonLegacy = (): Promise<void> => storage.set(ADOPTED_KEY, true);
