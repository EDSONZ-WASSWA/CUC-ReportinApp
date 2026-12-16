import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';

import { api, ApiError } from './api';
import { registerForPush } from './push';
import { clearToken, getToken, setToken } from './storage';

export type User = {
  id: number;
  name: string;
  email: string;
  phone: string;
  status: 'pending' | 'approved' | 'rejected' | 'deactivated';
  must_change_password: boolean;
  language: 'en' | 'lg';
  theme: 'light' | 'dark' | 'system';
  lite_look: boolean;
  conference: { id: number; name: string; slug: string; logo_url?: string | null } | null;
  roles: string[];
  permissions: string[];
  postings: { position: string; district: { id: number; name: string }; zone: { id: number; name: string } }[];
  zone_leaderships?: { zone: { id: number; code: string; name: string } }[];
};

type AuthState = {
  user: User | null;
  loading: boolean;
  signIn: (identifier: string, password: string) => Promise<User>;
  signOut: () => Promise<void>;
  refresh: () => Promise<void>;
  can: (permission: string) => boolean;
};

const AuthContext = createContext<AuthState | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null);
  const [loading, setLoading] = useState(true);

  const refresh = useCallback(async () => {
    try {
      const token = await getToken();
      if (!token) {
        setUser(null);
        return;
      }
      const data = await api<{ user: User }>('me');
      setUser(data.user);
      if (data.user.status === 'approved') void registerForPush();
    } catch (error) {
      if (error instanceof ApiError && (error.status === 401 || error.status === 0)) setUser(null);
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- async refresh populates state
    refresh().finally(() => setLoading(false));
  }, [refresh]);

  const signIn = useCallback(async (identifier: string, password: string) => {
    const data = await api<{ token: string; user: User }>('auth/login', {
      method: 'POST',
      auth: false,
      body: { identifier, password, device_name: 'app' },
    });
    await setToken(data.token);
    setUser(data.user);
    if (data.user.status === 'approved') void registerForPush();
    return data.user;
  }, []);

  const signOut = useCallback(async () => {
    try {
      await api('auth/logout', { method: 'POST' });
    } catch {
      // a dead server must not trap the user in the app
    }
    await clearToken();
    setUser(null);
  }, []);

  const can = useCallback((permission: string) => user?.permissions.includes(permission) ?? false, [user]);

  const value = useMemo(
    () => ({ user, loading, signIn, signOut, refresh, can }),
    [user, loading, signIn, signOut, refresh, can],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthState {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth must be used inside AuthProvider');
  return ctx;
}
