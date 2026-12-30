/** The web has no app lock (L279): its sessions have their own idle limit. */
export function useAppLock(): null {
  return null;
}

export function useLockCleared(_userId: number | null): boolean {
  return true;
}
