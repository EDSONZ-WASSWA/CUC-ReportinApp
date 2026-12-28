import { storage } from './storage';

/**
 * Read-through cache for server payloads needed offline: opened drafts
 * (submission show incl. definition), the My Forms list, form definitions.
 */
export const cacheKeys = {
  submission: (id: number) => `offline:sub:${id}`,
  myForms: 'offline:my-forms',
  /** The last `/me` user (L205), see lib/meSession.ts. */
  me: 'offline:me',
  formDef: (formKey: string) => `offline:formdef:${formKey}`,
};

export async function cachePut<T>(key: string, value: T): Promise<void> {
  try {
    await storage.set(key, value);
  } catch {
    // cache failures never break the screen
  }
}

export async function cacheRemove(key: string): Promise<void> {
  try {
    await storage.remove(key);
  } catch {
    // cache failures never break the screen
  }
}

export async function cacheGet<T>(key: string): Promise<T | null> {
  try {
    return await storage.get<T>(key);
  } catch {
    return null;
  }
}
