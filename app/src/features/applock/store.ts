/** What the app lock keeps on the device, per account. Kept through sign-out: none of it is personal data. */
import { storage } from '../../offline/storage';

const key = (name: 'off' | 'warned' | 'failures', userId: number) => `applock:${name}:${userId}`;

export const isSwitchedOff = async (userId: number): Promise<boolean> => (await storage.get<boolean>(key('off', userId))) === true;
export const switchOff = (userId: number, off: boolean): Promise<void> => storage.set(key('off', userId), off);

export const wasWarned = async (userId: number): Promise<boolean> => (await storage.get<boolean>(key('warned', userId))) === true;
export const noteWarned = (userId: number): Promise<void> => storage.set(key('warned', userId), true);

/** Failed attempts survive a restart, so closing the app does not give five more. */
export async function addFailure(userId: number): Promise<number> {
  const next = ((await storage.get<number>(key('failures', userId))) ?? 0) + 1;
  await storage.set(key('failures', userId), next);
  return next;
}
export const clearFailures = (userId: number): Promise<void> => storage.remove(key('failures', userId));
