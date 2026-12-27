/**
 * L205, L206: the app opens offline with the last signed-in user, and everything personal it stores is that
 * person's. The last `/me` answer is kept under their id; a 401, signing out, a deactivated or rejected account
 * or another person's sign-in ends the session. The stored user's permissions only decide what the app shows:
 * the server checks every request. Free of React and Expo imports, so Vitest runs it in node.
 */
import { cacheGet, cachePut } from '../offline/cache';
import { getOwner, setOwner, userKey } from '../offline/owner';
import { abandonLegacy, adoptLegacy, clearServerData, dropStoredMe, wipeUser } from '../offline/person';
import { storage } from '../offline/storage';

type Me = { id: number; status: string; name?: string };

export type TokenStore = { getToken: () => Promise<string | null>; clearToken: () => Promise<void> };

/** Whose token this device holds. */
const HOLDER_KEY = 'offline:owner';

/** A pending account keeps its session (L205): the server grants it nothing anyway. */
const closed = (user: Me): boolean => user.status === 'deactivated' || user.status === 'rejected';

const holder = async (): Promise<number | null> => storage.get<number>(HOLDER_KEY);

export async function storedUser<U extends Me>(): Promise<U | null> {
  const id = await holder();
  return id === null ? null : cacheGet<U>(userKey(id, 'me'));
}

async function keep(user: Me): Promise<void> {
  setOwner(user.id);
  await cachePut(userKey(user.id, 'me'), user);
  await cachePut(HOLDER_KEY, user.id);
}

async function forgetHolder(): Promise<void> {
  const id = await holder();
  await storage.remove(HOLDER_KEY);
  if (id !== null) await dropStoredMe(id);
}

/** The session ends: the token and the stored user go. Unsent changes stay under their owner. */
export async function endSession(tokens: TokenStore): Promise<void> {
  try {
    await tokens.clearToken();
  } finally {
    await forgetHolder();
    await abandonLegacy();
  }
}

/** Sign-out: also clears what the server can send again, and keeps the queue (L206). */
export async function signOutSession(tokens: TokenStore): Promise<void> {
  const id = getOwner() ?? (await holder());
  await endSession(tokens);
  if (id !== null) await clearServerData(id);
  setOwner(null);
}

/** After a sign-in: another person's session goes, and this one is kept. */
export async function rememberSignIn(user: Me): Promise<void> {
  if ((await holder()) !== user.id) await forgetHolder();
  await abandonLegacy();
  if (closed(user)) await wipeUser(user.id);
  else await keep(user);
  setOwner(user.id);
}

export type Loaded<U> = { user: U | null; stale: boolean; serverDown?: boolean };

/**
 * Who is signed in, from `GET /me` or, with no connection or no server, from the stored user. `stale` means
 * `/me` still has to be asked. Null leaves the session as it is.
 */
export async function loadUser<U extends Me>(deps: TokenStore & { fetchMe: () => Promise<U> }): Promise<Loaded<U> | null> {
  if (!(await deps.getToken())) {
    await abandonLegacy();
    setOwner(null);
    return { user: null, stale: false };
  }
  try {
    const user = await deps.fetchMe();
    if (closed(user)) {
      // AGENT_PROMPT: a deactivated account's local data is wiped at the next sync.
      await wipeUser(user.id);
      await endSession(deps);
      setOwner(null);
    } else {
      await adoptLegacy(user.id);
      await keep(user);
    }
    return { user, stale: false };
  } catch (error) {
    const status = (error as { status?: number }).status ?? -1;
    if (status === 401) {
      await endSession(deps);
      setOwner(null);
      return { user: null, stale: false };
    }
    if (status !== 0 && status < 500) return null;
    const stored = await storedUser<U>();
    if (stored) setOwner(stored.id);
    return { user: stored, stale: true, serverDown: status >= 500 };
  }
}

/** Says when the connection has come back while something waits for it. */
export function reconnectWatcher(): (waiting: boolean, online: boolean) => boolean {
  let wasOnline = true;
  return (waiting, online) => {
    const returned = online && !wasOnline;
    wasOnline = online;
    return waiting && returned;
  };
}
