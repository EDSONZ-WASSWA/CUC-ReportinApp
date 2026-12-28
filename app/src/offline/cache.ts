import { ownKey } from './owner';
import { storage } from './storage';

/**
 * Read-through cache for server payloads needed offline: opened drafts
 * (submission show incl. definition), the My Forms list, form definitions.
 */
export const cacheKeys = {
  /** The signed-in person's (L206): null with nobody signed in. */
  submission: (id: number) => ownKey(`sub:${id}`),
  myForms: () => ownKey('my-forms'),
  /** Shared: a form definition holds nothing personal. */
  formDef: (formKey: string) => `offline:formdef:${formKey}`,
};

export async function cachePut<T>(key: string | null, value: T): Promise<void> {
  if (key === null) return;
  try {
    await storage.set(key, value);
  } catch {
    // cache failures never break the screen
  }
}

export async function cacheGet<T>(key: string | null): Promise<T | null> {
  if (key === null) return null;
  try {
    return await storage.get<T>(key);
  } catch {
    return null;
  }
}
