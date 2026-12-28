/**
 * Key-value storage adapter: AsyncStorage on native, localStorage on web.
 * Platform is detected by the presence of localStorage so this module stays
 * importable in plain-node tests (no react-native import).
 * All values are JSON-serialised strings.
 */
type Backend = {
  getItem(key: string): Promise<string | null>;
  setItem(key: string, value: string): Promise<void>;
  removeItem(key: string): Promise<void>;
  getAllKeys(): Promise<readonly string[]>;
};

const webBackend: Backend = {
  async getAllKeys() {
    try {
      const s = globalThis.localStorage;
      return s ? Array.from({ length: s.length }, (_, i) => s.key(i)).filter((k): k is string => k !== null) : [];
    } catch {
      return [];
    }
  },
  async getItem(key) {
    try {
      return globalThis.localStorage?.getItem(key) ?? null;
    } catch {
      return null;
    }
  },
  async setItem(key, value) {
    try {
      globalThis.localStorage?.setItem(key, value);
    } catch {
      // storage full/blocked — offline cache degrades silently
    }
  },
  async removeItem(key) {
    try {
      globalThis.localStorage?.removeItem(key);
    } catch {
      // ignore
    }
  },
};

let nativeBackend: Backend | null = null;
function native(): Backend {
  if (!nativeBackend) {
    // Lazy require so web bundles never resolve the native module.
    // eslint-disable-next-line @typescript-eslint/no-require-imports
    nativeBackend = require('@react-native-async-storage/async-storage').default as Backend;
  }
  return nativeBackend;
}

const backend = (): Backend =>
  (typeof globalThis.localStorage !== 'undefined' && globalThis.localStorage !== null ? webBackend : native());

export const storage = {
  async keys(): Promise<string[]> {
    return [...(await backend().getAllKeys())];
  },
  async get<T>(key: string): Promise<T | null> {
    const raw = await backend().getItem(key);
    if (raw == null) return null;
    try {
      return JSON.parse(raw) as T;
    } catch {
      return null;
    }
  },
  set(key: string, value: unknown): Promise<void> {
    return backend().setItem(key, JSON.stringify(value));
  },
  remove(key: string): Promise<void> {
    return backend().removeItem(key);
  },
};
