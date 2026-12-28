/**
 * L217.2: an open web tab that loses its connection can still open the screens of its menu. Each screen's script is
 * otherwise downloaded on its first visit. Free of React, so Vitest runs it in node.
 *
 * `router.prefetch` cannot do this here: it preloads a screen into the navigator, and the shell's `Slot` renders only
 * the focused one, so no script is fetched. A dynamic `import()` of the route file fetches the same script and mounts
 * nothing, dynamic routes included.
 */
export function screenPrefetcher(load: (screen: string) => Promise<unknown>) {
  const fetched = new Set<string>();
  return ({ platform, online, signedIn, screens }: { platform: string; online: boolean; signedIn: boolean; screens: readonly string[] }): boolean => {
    if (platform !== 'web' || !online || !signedIn) return false;
    // The menu can grow later (a sign-off appears, the view changes): only what is new is fetched.
    const wanted = screens.filter((s) => !fetched.has(s));
    for (const screen of wanted) {
      fetched.add(screen);
      // A connection lost on the way: tried again the next time.
      void load(screen).catch(() => {
        fetched.delete(screen);
      });
    }
    return wanted.length > 0;
  };
}
