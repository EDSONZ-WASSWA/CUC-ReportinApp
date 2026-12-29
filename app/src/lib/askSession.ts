/**
 * L210.1: an answer belongs to the session that asked. Taken before a request; whatever the answer would change
 * is changed only while the same token and the same person are still stored. Pure, so Vitest runs it in node.
 */
import { cacheGet, cachePut } from '../offline/cache';
import { getOwner, userKey } from '../offline/owner';

export type Identity = { id: number; name?: string; email?: string; phone?: string };

/** `who` is the asker's stored record as it was then: sign-out may have removed it by the time the answer comes. */
export type AskedSession = { token: string | null; owner: number | null; who: Identity | null; unchanged: () => Promise<boolean> };

export async function askSession(getToken: () => Promise<string | null>): Promise<AskedSession> {
  const owner = getOwner();
  const token = await getToken();
  const me = owner === null ? null : await cacheGet<Identity>(userKey(owner, 'me'));
  const who = me && owner !== null ? { id: owner, name: me.name, email: me.email, phone: me.phone } : null;
  return { token, owner, who, unchanged: async () => owner === getOwner() && token === (await getToken()) };
}

/**
 * Asks the server and keeps the answer under the key of who asked; with no connection, gives the kept copy back.
 * The key is worked out before the request, and nothing is read or written once another person is signed in.
 */
export async function readThrough<T>(
  getToken: () => Promise<string | null>,
  cacheKey: () => string | null,
  request: () => Promise<T>,
  /** How the answer is saved; reports are saved by the rule of L320.1. */
  save: (key: string | null, answer: T, owner: number | null) => unknown = cachePut,
): Promise<T> {
  const key = cacheKey();
  const asked = await askSession(getToken);
  try {
    const answer = await request();
    if (await asked.unchanged()) void save(key, answer, asked.owner);
    return answer;
  } catch (error) {
    if ((error as { status?: number }).status === 0 && (await asked.unchanged())) {
      const kept = await cacheGet<T>(key);
      if (kept) return kept;
    }
    throw error;
  }
}
