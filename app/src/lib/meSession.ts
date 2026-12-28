/**
 * L205: the app opens offline with the last signed-in user. The last `/me` user is kept in the offline cache;
 * a 401, signing out, an account that is not approved or another person's sign-in clears it. The stored user's
 * permissions only decide what the app shows: the server checks every request. Free of React and Expo imports,
 * so Vitest runs it in node.
 */
import { cacheGet, cacheKeys, cachePut, cacheRemove } from '../offline/cache';

type Me = { id: number; status: string };

export type TokenStore = { getToken: () => Promise<string | null>; clearToken: () => Promise<void> };

export const storedUser = <U extends Me>(): Promise<U | null> => cacheGet<U>(cacheKeys.me);

export const forgetUser = (): Promise<void> => cacheRemove(cacheKeys.me);

/** Ends the session on this device: the token and the stored user. */
export async function endSession(tokens: TokenStore): Promise<void> {
  try {
    await tokens.clearToken();
  } finally {
    await forgetUser();
  }
}

/** After a sign-in: another person's stored user goes, and this one is kept when approved. */
export async function rememberSignIn(user: Me): Promise<void> {
  if ((await storedUser())?.id !== user.id) await forgetUser();
  if (user.status === 'approved') await cachePut(cacheKeys.me, user);
}

/**
 * Who is signed in, from `GET /me` or, with no connection, from the stored user. `stale` means `/me` still has
 * to be asked. Null leaves the session as it is (a server error says nothing about who is signed in).
 */
export async function loadUser<U extends Me>(
  deps: TokenStore & { fetchMe: () => Promise<U> },
): Promise<{ user: U | null; stale: boolean } | null> {
  if (!(await deps.getToken())) return { user: null, stale: false };
  try {
    const user = await deps.fetchMe();
    // A pending, rejected or deactivated account is shown where it belongs, and nothing of it is kept.
    if (user.status === 'approved') await cachePut(cacheKeys.me, user);
    else await endSession(deps);
    return { user, stale: false };
  } catch (error) {
    const status = (error as { status?: number }).status;
    if (status === 401) {
      await endSession(deps);
      return { user: null, stale: false };
    }
    return status === 0 ? { user: await storedUser<U>(), stale: true } : null;
  }
}

/** Says when the connection has come back while `/me` is still to be asked. */
export function reconnectWatcher(): (stale: boolean, online: boolean) => boolean {
  let wasOnline = true;
  return (stale, online) => {
    const returned = online && !wasOnline;
    wasOnline = online;
    return stale && returned;
  };
}
