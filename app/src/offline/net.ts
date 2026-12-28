import { useEffect, useState } from 'react';

import { rememberOnline } from '../lib/deviceOnline';

/** True when the device reports connectivity. Unknown → optimistic true. */
export async function isOnline(): Promise<boolean> {
  if (typeof navigator !== 'undefined' && 'onLine' in navigator) {
    return navigator.onLine !== false;
  }
  try {
    // eslint-disable-next-line @typescript-eslint/no-require-imports
    const Network = require('expo-network') as typeof import('expo-network');
    const state = await Network.getNetworkStateAsync();
    rememberOnline(state.isConnected !== false);
    return state.isConnected !== false;
  } catch {
    return true;
  }
}

/**
 * Reactive connectivity flag for the global offline banner (spec 7.9).
 * Web: `online`/`offline` window events. Native: expo-network poll every 20s.
 */
export function useOnline(): boolean {
  const [online, setOnline] = useState(true);

  useEffect(() => {
    let alive = true;
    const check = () => void isOnline().then((v) => { if (alive) setOnline(v); });
    check();

    if (typeof window !== 'undefined' && 'addEventListener' in window) {
      window.addEventListener('online', check);
      window.addEventListener('offline', check);
      return () => {
        alive = false;
        window.removeEventListener('online', check);
        window.removeEventListener('offline', check);
      };
    }
    const timer = setInterval(check, 20_000);
    return () => {
      alive = false;
      clearInterval(timer);
    };
  }, []);

  return online;
}
