/**
 * L205, L206: the app opens offline with the last signed-in user, and everything personal it stores is that
 * person's. The last `/me` answer is kept under their id; a 401, signing out, a deactivated or rejected account
 * or another person's sign-in ends the session. The stored user's permissions only decide what the app shows:
 * the server checks every request. Free of React and Expo imports, so Vitest runs it in node.
 */
import { cacheGet, cachePut } from '../offline/cache';
import { sweepCopies } from '../offline/copies';
import { getOwner, setOwner, userKey } from '../offline/owner';
import { abandonLegacy, adoptLegacy, clearServerData, dropStoredMe, usersMatching, unwipe, wipeUser } from '../offline/person';
import { storage } from '../offline/storage';
import { detail } from './secondStep';
import { emitAccountClosed, emitSessionEnded, noteSessionEnd, runLeaveDevice } from './session';

type Me = { id: number; status: string; name?: string };

export type TokenStore = { getToken: () => Promise<string | null>; clearToken: () => Promise<void> };

/** Whose token this device holds. */
const HOLDER_KEY = 'offline:owner';

/** A pending account keeps its session (L205): the server grants it nothing anyway. */
const closed = (user: Me): boolean => user.status === 'deactivated' || user.status === 'rejected' || user.status === 'suspended';

const holder = async (): Promise<number | null> => storage.get<number>(HOLDER_KEY);

export async function storedUser<U extends Me>(): Promise<U | null> {
  const id = await holder();
  return id === null ? null : cacheGet<U>(userKey(id, 'me'));
}

async function keep(user: Me): Promise<void> {
  unwipe(user.id);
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

/** L207.1, L246.4: the codes of a token, or a sign-in, of an account that is deactivated, rejected or suspended. */
export const accountClosed = (code: string | undefined): boolean =>
  code === 'account_deactivated' || code === 'account_rejected' || code === 'account_suspended';

/** The account is no longer active: everything of that person leaves the device, the queue included. */
export async function closeAccount(tokens: TokenStore, userId: number | null = null): Promise<void> {
  const id = userId ?? (await holder());
  setOwner(null);
  if (id !== null) await wipeUser(id);
  await endSession(tokens);
}

/**
 * A `401` to a request that carried `sent`, made by `sender`: wipe for a closed account, else only end the
 * session (L205). Nothing happens once another token is stored (L210.1).
 */
export async function refuseToken(tokens: TokenStore, sent: string | null, code: string | undefined, sender: number | null = null, reason?: unknown): Promise<void> {
  if (!sent || sent !== (await tokens.getToken())) return;
  if (!accountClosed(code)) {
    await endSession(tokens);
    setOwner(null);
    if (code === 'session_expired') noteSessionEnd(reason === 'idle' ? 'idle' : 'ended');
    emitSessionEnded();
    return;
  }
  await closeAccount(tokens, sender);
  emitAccountClosed(code);
}

/** L216.2: a `401` to a request that had no token while someone is shown: another tab took the session. */
export async function refuseUnsigned(tokens: TokenStore, sender: number | null): Promise<void> {
  if (sender === null || getOwner() !== sender) return;
  if (!(await tokens.getToken())) await endSession(tokens);
  setOwner(null);
  emitSessionEnded();
}

/**
 * A sign-in answered `403 account_deactivated` or `account_rejected`: the data of the person that email or phone belongs to is wiped
 * (the path of a device offline longer than the server remembers the token). False when nobody stored matches.
 */
export async function closeByIdentifier(tokens: TokenStore, identifier: string): Promise<boolean> {
  const ids = await usersMatching(identifier);
  const held = await holder();
  for (const id of ids) {
    if (id === held) await closeAccount(tokens, id);
    else await wipeUser(id);
  }
  return ids.length > 0;
}

/** L207.1, L208.3: wipes on a sign-in refused because the account is deactivated or rejected, and on nothing else. */
export async function closeRefusedSignIn(tokens: TokenStore, identifier: string, error: unknown): Promise<boolean> {
  const { status, code } = error as { status?: number; code?: string };
  return status === 403 && accountClosed(code) && closeByIdentifier(tokens, identifier);
}

/**
 * Sign-out: also clears what the server can send again, and keeps the queue (L206). `who` and `sent` are the
 * person and token that signed out; a sign-in made meanwhile is left alone (L210.1). False when there was one.
 */
export async function signOutSession(tokens: TokenStore, who: number | null = getOwner(), sent?: string | null): Promise<boolean> {
  const id = who ?? (await holder());
  const now = await tokens.getToken();
  const replaced = sent !== undefined && now !== null && now !== sent;
  if (!replaced) await endSession(tokens);
  if (id !== null && !(replaced && getOwner() === id)) await clearServerData(id);
  await runLeaveDevice();
  if (!replaced) setOwner(null);
  return !replaced;
}

/** After a sign-in: another person's session goes, and this one is kept. */
export async function rememberSignIn(user: Me): Promise<void> {
  if ((await holder()) !== user.id) await forgetHolder();
  await abandonLegacy();
  if (closed(user)) await wipeUser(user.id);
  else await keep(user);
  setOwner(user.id);
  await sweepCopies();
}

export type Loaded<U> = { user: U | null; stale: boolean; serverDown?: boolean; closed?: boolean; suspended?: boolean };

/**
 * Who is signed in, from `GET /me` or, with no connection or no server, from the stored user. `stale` means
 * `/me` still has to be asked. Null leaves the session as it is.
 */
export async function loadUser<U extends Me>(deps: TokenStore & { fetchMe: () => Promise<U> }): Promise<Loaded<U> | null> {
  const owner = getOwner();
  const sent = await deps.getToken();
  if (!sent) {
    await abandonLegacy();
    setOwner(null);
    await sweepCopies();
    return { user: null, stale: false };
  }
  try {
    const user = await deps.fetchMe();
    // L210.1: an answer to a session that is gone changes nothing.
    if ((await deps.getToken()) !== sent) return null;
    // A 200 that carries no user (a captive portal's page) is no answer at all.
    if (!user || typeof user.id !== 'number') throw Object.assign(new Error('network'), { status: 0 });
    if (closed(user)) {
      // AGENT_PROMPT: a deactivated account's local data is wiped at the next sync.
      await wipeUser(user.id);
      await endSession(deps);
      setOwner(null);
      return { user, stale: false, closed: true, ...(user.status === 'suspended' ? { suspended: true } : {}) };
    }
    await adoptLegacy(user.id);
    await keep(user);
    await sweepCopies();
    return { user, stale: false };
  } catch (error) {
    const status = (error as { status?: number }).status ?? -1;
    const now = await deps.getToken();
    if (status === 401) {
      if (now !== null && now !== sent) return null;
      const { code, details } = error as { code?: string; details?: unknown };
      // The API client has usually done this already; the token is then gone.
      if (now === sent) await refuseToken(deps, sent, code, owner, detail(details, 'reason'));
      setOwner(null);
      await sweepCopies();
      return { user: null, stale: false, ...(accountClosed(code) ? { closed: true } : {}), ...(code === 'account_suspended' ? { suspended: true } : {}) };
    }
    if (now !== sent) return null;
    if (status !== 0 && status < 500) return null;
    const stored = await storedUser<U>();
    if (stored) setOwner(stored.id);
    await sweepCopies();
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
