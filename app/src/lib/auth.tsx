import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';

import { useQueryClient } from '@tanstack/react-query';
import { Platform } from 'react-native';

import { useOnline } from '../offline/net';
import { getOwner, setOwner } from '../offline/owner';
import { sendQueued } from '../offline/send';
import { api, ApiError, assertSignedIn } from './api';
import './exportsFolder';
import { watchOtherTabs } from './otherTabs';
import { closeRefusedSignIn, loadUser, reconnectWatcher, rememberSignIn, signOutSession } from './meSession';
import { registerForPush } from './push';
import { onAccountClosed, onPasswordChangeRequired, onSessionEnded } from './session';
import { clearToken, getToken, setToken } from './storage';

export type User = {
  id: number;
  name: string;
  email: string;
  phone: string;
  status: 'pending' | 'approved' | 'rejected' | 'deactivated';
  must_change_password: boolean;
  /** When the temporary password set by the IT admin stops working (D76); null otherwise. */
  password_temporary_until?: string | null;
  language: 'en' | 'lg';
  theme: 'light' | 'dark' | 'system';
  lite_look: boolean;
  conference: { id: number; name: string; slug: string; logo_url?: string | null } | null;
  roles: string[];
  permissions: string[];
  postings: { position: string; district: { id: number; name: string }; zone: { id: number; name: string } }[];
  /** `type` tells a zone leader from a station director (API_CONTRACT Phase 6, L177). */
  zone_leaderships?: { zone: { id: number; code: string; name: string }; type?: 'zone' | 'station' }[];
  /** Every current posting of any type (D40); a unit posting carries the department or office. */
  /** L204: the views the user may switch between, the same list as the dashboard's `context.views`; absent on an older server. */
  views?: string[];
  all_postings?: { post_type: string; position: string; unit: { id: number; key: string; name: string; kind: string } | null }[];
};

type AuthState = {
  user: User | null;
  loading: boolean;
  /** L205: `/me` could not be reached; `user` is the stored one, or null when there is none. */
  offline: boolean;
  /** L205: the server answered with a 5xx (maintenance included). */
  serverDown: boolean;
  /** L207.1: the account was found deactivated or rejected and its data has left the device. */
  closed: boolean;
  signIn: (identifier: string, password: string) => Promise<User>;
  signOut: () => Promise<void>;
  /** Asks `/me` again and returns who is signed in. */
  refresh: () => Promise<User | null>;
  can: (permission: string) => boolean;
};

const AuthContext = createContext<AuthState | null>(null);

/** While `/me` is unanswered it is asked again this often: a weak signal gives no "online" event. */
const STALE_RETRY_MS = 60_000;

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null);
  const [loading, setLoading] = useState(true);

  const [offline, setOffline] = useState(false);
  const [serverDown, setServerDown] = useState(false);
  const [closed, setClosed] = useState(false);
  const online = useOnline();
  const qc = useQueryClient();
  const [cameBack] = useState(reconnectWatcher);
  // L206: what one person fetched is not shown to the next.
  const shownRef = useRef<number | null>(null);
  const show = useCallback((next: User | null) => {
    if (shownRef.current !== null && shownRef.current !== next?.id) qc.clear();
    shownRef.current = next?.id ?? null;
    setUser(next);
  }, [qc]);
  const [returned] = useState(reconnectWatcher);
  const userRef = useRef<User | null>(null);
  // L216.2: the token this tab is signed in with.
  const heldRef = useRef<string | null>(null);
  useEffect(() => {
    userRef.current = user;
  }, [user]);

  // Before the first refresh, so a refusal at start is heard.
  useEffect(
    () =>
      onAccountClosed(() => {
        setClosed(true);
        show(null);
      }),
    [show],
  );

  // L210.4: a refused token signs the person out on screen at once, not only in storage.
  useEffect(
    () =>
      onSessionEnded(() => {
        heldRef.current = null;
        setOwner(null);
        show(null);
        setOffline(false);
        setServerDown(false);
      }),
    [show],
  );

  const refresh = useCallback(async () => {
    const sent = await getToken();
    // Held from the start, so another tab's write during the first load is not taken for a change.
    heldRef.current ??= sent;
    const answer = await loadUser<User>({
      getToken,
      clearToken,
      fetchMe: async () => (await api<{ user: User }>('me')).user,
    });
    if (!answer) return userRef.current;
    if (answer.closed) setClosed(true);
    heldRef.current = answer.closed || !answer.user ? null : sent;
    show(answer.closed ? null : answer.user);
    setOffline(answer.stale);
    setServerDown(!!answer.serverDown);
    if (!answer.stale && answer.user?.status === 'approved' && !answer.user.must_change_password) void registerForPush();
    return answer.closed ? null : answer.user;
  }, [show]);

  // L216.2: another tab signed out or signed someone in. This tab forgets what it shows; what is stored is theirs.
  useEffect(() => {
    if (Platform.OS !== 'web') return undefined;
    return watchOtherTabs(window, {
      getToken,
      held: () => heldRef.current,
      onChange: (token) => {
        heldRef.current = null;
        setOwner(null);
        qc.clear();
        show(null);
        setOffline(false);
        setServerDown(false);
        if (token) void refresh();
      },
    });
  }, [qc, show, refresh]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- async refresh populates state
    if (returned(offline, online)) void refresh();
  }, [returned, offline, online, refresh]);

  // L206: the signed-in person's queued changes go out when they are signed in and the server answers.
  const sender = user && !offline && user.status === 'approved' && !user.must_change_password ? user.id : null;
  const send = useCallback(async (userId: number) => {
    if (getOwner() !== userId) return;
    const sent = await sendQueued(userId, (id, body) => api(`submissions/${id}`, { method: 'PUT', body, anySession: true }));
    // Signed out or replaced while sending: the new person's screens have nothing to reload.
    if (sent.length === 0 || getOwner() !== userId) return;
    void qc.invalidateQueries({ queryKey: ['submission'] });
    void qc.invalidateQueries({ queryKey: ['my-forms'] });
  }, [qc]);
  useEffect(() => {
    if (sender !== null) void send(sender);
  }, [sender, send]);
  useEffect(() => {
    if (cameBack(sender !== null, online) && sender !== null) void send(sender);
  }, [cameBack, sender, online, send]);

  useEffect(() => {
    if (!offline) return undefined;
    const timer = setInterval(() => void refresh(), STALE_RETRY_MS);
    return () => clearInterval(timer);
  }, [offline, refresh]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- async refresh populates state
    refresh().finally(() => setLoading(false));
  }, [refresh]);

  // D76: any call answering 403 password_change_required flags the session; the entry screens
  // and the signed-in shell then route to "Choose a new password".
  useEffect(
    () =>
      onPasswordChangeRequired(() =>
        setUser((current) => (current && !current.must_change_password ? { ...current, must_change_password: true } : current)),
      ),
    [],
  );

  const signIn = useCallback(async (identifier: string, password: string) => {
    setClosed(false);
    let data: { token: string; user: User };
    try {
      data = await api<{ token: string; user: User }>('auth/login', {
        method: 'POST',
        auth: false,
        body: { identifier, password, device_name: 'app' },
      });
      assertSignedIn(data);
    } catch (error) {
      if (error instanceof ApiError && await closeRefusedSignIn({ getToken, clearToken }, identifier, error)) {
        setClosed(true);
      }
      throw error;
    }
    await setToken(data.token);
    await rememberSignIn(data.user);
    heldRef.current = data.token;
    show(data.user);
    setOffline(false);
    setServerDown(false);
    if (data.user.status === 'approved' && !data.user.must_change_password) void registerForPush();
    return data.user;
  }, [show]);

  const signOut = useCallback(async () => {
    // Who is signing out, taken before the request (L210.1).
    const who = getOwner();
    const sent = await getToken();
    try {
      await api('auth/logout', { method: 'POST' });
    } catch {
      // a dead server must not trap the user in the app
    }
    if (!(await signOutSession({ getToken, clearToken }, who, sent))) return;
    heldRef.current = null;
    show(null);
    setOffline(false);
    setServerDown(false);
  }, [show]);

  const can = useCallback((permission: string) => user?.permissions.includes(permission) ?? false, [user]);

  const value = useMemo(
    () => ({ user, loading, offline, serverDown, closed, signIn, signOut, refresh, can }),
    [user, loading, offline, serverDown, closed, signIn, signOut, refresh, can],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthState {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth must be used inside AuthProvider');
  return ctx;
}
