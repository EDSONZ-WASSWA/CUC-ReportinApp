/**
 * L217.2: an open web tab that loses its connection can still open the screens a person needs to fill and read a
 * report. Each screen's script is otherwise downloaded on its first visit. Free of React, so Vitest runs it in node.
 *
 * `router.prefetch` cannot do this here: it preloads a screen into the navigator, and the shell's `Slot` renders only
 * the focused one, so no script is fetched. A dynamic `import()` of the route file fetches the same script and mounts
 * nothing, dynamic routes included.
 */
export function screenPrefetcher(load: () => Promise<unknown>) {
  let done = false;
  return ({ platform, online, signedIn }: { platform: string; online: boolean; signedIn: boolean }): boolean => {
    if (done || platform !== 'web' || !online || !signedIn) return false;
    done = true;
    // A connection lost on the way: tried again the next time.
    void load().catch(() => {
      done = false;
    });
    return true;
  };
}
