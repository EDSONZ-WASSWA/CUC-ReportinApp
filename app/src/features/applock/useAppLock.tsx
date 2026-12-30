/**
 * L279: on a phone the app asks for the fingerprint, face or device PIN when it starts with a saved session and
 * when it returns after `app_lock_minutes` in the background. The web has `useAppLock.web.ts`.
 */
import * as LocalAuthentication from 'expo-local-authentication';
import { router } from 'expo-router';
import { useCallback, useEffect, useRef, useState, useSyncExternalStore, type ReactNode } from 'react';
import { AppState, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useAuth } from '../../lib/auth';
import { useConfig } from '../../lib/ConfigProvider';
import { noteSessionEnd, type SessionEnd } from '../../lib/session';
import { useTheme } from '../../lib/theme';
import { LockScreen } from './LockScreen';
import { countsAsFailure, DEFAULT_MINUTES, firstScreen, lockDue, lockRequired, MAX_FAILURES, noDeviceLock, type LockScreenKind } from './model';
import { addFailure, clearFailures, isSwitchedOff, noteWarned, wasWarned } from './store';

const hasDeviceLock = async (): Promise<boolean> =>
  (await LocalAuthentication.getEnrolledLevelAsync().catch(() => LocalAuthentication.SecurityLevel.NONE)) !== LocalAuthentication.SecurityLevel.NONE;

/** Whose signed-in screens may render: nobody's until the device has answered (L283.9). */
let clearedFor: number | null = null;
const clearedListeners = new Set<() => void>();
const setCleared = (id: number | null) => {
  if (id === clearedFor) return;
  clearedFor = id;
  clearedListeners.forEach((listener) => listener());
};
const subscribeCleared = (listener: () => void) => {
  clearedListeners.add(listener);
  return () => { clearedListeners.delete(listener); };
};

export function useLockCleared(userId: number | null): boolean {
  const cleared = useSyncExternalStore(subscribeCleared, () => clearedFor, () => clearedFor);
  return userId !== null && cleared === userId;
}

export function useAppLock(): ReactNode | null {
  const { user, freshSignIn, signOut } = useAuth();
  const { config } = useConfig();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [state, setState] = useState<{ id: number; kind: LockScreenKind } | null>(null);
  const latest = useRef({ user, freshSignIn, minutes: DEFAULT_MINUTES, state });
  useEffect(() => {
    latest.current = { user, freshSignIn, minutes: config.signed_in?.app_lock_minutes ?? DEFAULT_MINUTES, state };
  });
  const prompting = useRef(false);

  const leave = useCallback(async (why: SessionEnd) => {
    // Noted first: the sign-in screen may draw before the sign-out has finished.
    noteSessionEnd(why);
    await signOut();
    router.replace('/login');
  }, [signOut]);

  const decide = useCallback(async (freshly: boolean) => {
    const person = latest.current.user;
    if (!person) return;
    const id = person.id;
    const kind = firstScreen({
      hasDeviceLock: await hasDeviceLock(),
      required: lockRequired(person),
      switchedOff: await isSwitchedOff(id),
      warned: await wasWarned(id),
      freshSignIn: freshly,
    });
    setCleared(kind === 'setup' ? null : id);
    setState({ id, kind });
    // L283.9: a required account with no screen lock is signed out at once; the sign-in screen says why.
    if (kind === 'setup') await leave('no_screen_lock');
  }, [leave]);

  const unlock = useCallback(async () => {
    const id = latest.current.user?.id;
    if (id === undefined || prompting.current) return;
    prompting.current = true;
    try {
      const result = await LocalAuthentication.authenticateAsync({ promptMessage: t('app_lock.prompt'), cancelLabel: t('common.cancel') });
      if (result.success) {
        await clearFailures(id);
        setState({ id, kind: 'open' });
      } else if (noDeviceLock(result.error) && !(await hasDeviceLock())) {
        await decide(false);
      } else if (countsAsFailure(result.error) && (await addFailure(id)) >= MAX_FAILURES) {
        await clearFailures(id);
        await leave('lock_failed');
      }
    } finally {
      prompting.current = false;
    }
  }, [t, decide, leave]);

  const userId = user?.id ?? null;
  useEffect(() => {
    if (userId === null) {
      setCleared(null);
      // eslint-disable-next-line react-hooks/set-state-in-effect -- signed out: the next person starts unanswered
      setState(null);
    } else void decide(latest.current.freshSignIn);
  }, [userId, decide]);

  // The prompt comes up by itself when the lock does.
  const locked = state?.kind === 'locked' && state.id === userId;
  useEffect(() => {
    if (locked) void unlock();
  }, [locked, unlock]);

  useEffect(() => {
    let leftAt: number | null = null;
    const listener = AppState.addEventListener('change', (next) => {
      if (next === 'background') {
        leftAt ??= Date.now();
        return;
      }
      if (next !== 'active') return;
      const away = leftAt;
      leftAt = null;
      if (latest.current.state?.kind === 'open' && lockDue(away, Date.now(), latest.current.minutes)) void decide(false);
    });
    return () => listener.remove();
  }, [decide]);

  if (userId === null) return null;
  // Nothing of the person shows until the device has answered.
  if (state?.id !== userId) return <View style={{ flex: 1, backgroundColor: theme.page }} />;
  if (state.kind === 'open') return null;
  return (
    <LockScreen
      kind={state.kind}
      onUnlock={() => void unlock()}
      onContinue={() => { void noteWarned(userId).then(() => setState({ id: userId, kind: 'open' })); }}
      onSignOut={() => void leave(null)}
    />
  );
}
