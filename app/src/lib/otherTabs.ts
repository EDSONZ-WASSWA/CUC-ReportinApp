/**
 * L216.2: browser tabs share localStorage. A tab whose token is no longer the stored one has been signed out,
 * or someone else signed in, in another tab. Free of React, so Vitest runs it in node.
 */
const WATCHED = ['auth.token', 'offline:owner'];

export function watchOtherTabs(
  target: Pick<Window, 'addEventListener' | 'removeEventListener'>,
  deps: {
    getToken: () => Promise<string | null>;
    /** The token this tab holds; null when it is signed out. */
    held: () => string | null;
    onChange: (token: string | null) => void;
  },
): () => void {
  const listener = (event: Event) => {
    const { key } = event as StorageEvent;
    // A null key is `localStorage.clear()`.
    if (key !== null && !WATCHED.includes(key)) return;
    void deps.getToken().then((token) => {
      if (token !== deps.held()) deps.onChange(token);
    });
  };
  target.addEventListener('storage', listener);
  return () => target.removeEventListener('storage', listener);
}
