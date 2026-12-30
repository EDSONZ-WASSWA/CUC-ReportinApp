import Constants from 'expo-constants';
import { Platform } from 'react-native';

import { noteRefusal } from './appGate';
import { appHeaders, appIdentity } from './appHeaders';
import { refuseToken, refuseUnsigned } from './meSession';
import { requestIdOf, withReference } from './requestRef';
import { detail } from './secondStep';
import { emitPasswordChangeRequired, emitSecondStepEnrolmentRequired, isEnrolmentRequired, isPasswordChangeRequired } from './session';
import { REQUEST_MS, TRANSFER_MS, withTimeLimit } from './timeLimit';
import { getOwner } from '../offline/owner';
import { clearToken, getToken } from './storage';

/**
 * Base URL of the Laravel API. Overridable per build in app.config.ts extra.apiBaseUrl;
 * in development it defaults to the host machine of the Metro bundler so a phone on
 * the same network reaches `php artisan serve --host 0.0.0.0`.
 */
const LEGACY_API_BASE_KEY = ['cuc', 'api_base'].join('_');

function resolveBaseUrl(): string {
  // Escape hatch (web only, dev AND production): a stale bundle once shipped a
  // baked test API port to real users. `api_base` in localStorage wins over
  // every baked-in value so recovery is a one-line console command, not a
  // rebuild — also useful if the API ever moves to another host.
  if (Platform.OS === 'web') {
    try {
      let override = window.localStorage.getItem('api_base');
      if (!override) {
        // One-time read of the pre-phase-2 key, moved to the neutral name.
        const legacy = window.localStorage.getItem(LEGACY_API_BASE_KEY);
        if (legacy) {
          override = legacy;
          window.localStorage.setItem('api_base', legacy);
          window.localStorage.removeItem(LEGACY_API_BASE_KEY);
        }
      }
      if (override) return override.replace(/\/$/, '');
    } catch {
      // localStorage can be unavailable (private mode, sandboxed iframe)
    }
  }

  const configured = (Constants.expoConfig?.extra as { apiBaseUrl?: string } | undefined)?.apiBaseUrl;
  if (configured) return configured.replace(/\/$/, '');

  // The shared-hosting deployment serves the SPA and the Laravel API from the
  // same origin (SPA at /, API under /api), so the web build needs no baked URL
  // and works on whatever domain it is uploaded to.
  if (!__DEV__ && Platform.OS === 'web' && typeof window !== 'undefined' && window.location?.origin) {
    return `${window.location.origin}/api/v1`;
  }

  if (__DEV__) {
    // On web, `hostUri` is undefined — the web manifest is inlined at build time
    // from app.config.ts and carries no dev-server host. Deriving the API host from the
    // browser's own location lets a phone on the same Wi-Fi reach the dev API.
    if (Platform.OS === 'web' && typeof window !== 'undefined' && window.location?.hostname) {
      return `http://${window.location.hostname}:8000/api/v1`;
    }
    const hostUri = Constants.expoConfig?.hostUri;
    const host = hostUri?.split(':')[0];
    if (host && host !== 'localhost' && host !== '127.0.0.1') {
      return `http://${host}:8000/api/v1`;
    }
    return Platform.OS === 'android' ? 'http://10.0.2.2:8000/api/v1' : 'http://127.0.0.1:8000/api/v1';
  }
  return 'https://api.example.invalid/api/v1';
}

export const API_BASE = resolveBaseUrl();

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string,
    message: string,
    public fields?: Record<string, string[]>,
    public details?: unknown,
    /** `X-Request-Id` of the refused request (L269.3). */
    public requestId?: string,
  ) {
    // The one place the message is built: every screen that shows it shows the reference too (L274.1).
    // Field errors are the person's to fix, so they carry none.
    super(code === 'validation_failed' || code === 'validation' ? message : withReference(message, requestId));
    this.name = 'ApiError';
  }
}

/** A refused answer of a request made with `fetch` or a download: the gate hears of it (maintenance, update). */
export function refusedError(
  status: number,
  error: { code?: string; message?: string; details?: unknown } | undefined,
  headers: Parameters<typeof requestIdOf>[0],
  fallbackCode: string,
  fallbackMessage: string,
): ApiError {
  const code = String(error?.code ?? fallbackCode);
  const message = String(error?.message ?? fallbackMessage);
  noteRefusal(status, code, message, error?.details, appIdentity().client);
  return new ApiError(status, code, message, undefined, error?.details, requestIdOf(headers));
}

type Options = {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
  body?: unknown;
  auth?: boolean;
  /** The caller keeps the answer for the person who asked, by their id (a save, an edit): it is not thrown away. */
  anySession?: boolean;
};

/** For the requests made with `fetch` directly (uploads): the same handling of a refused token. */
export const tokenRefused = (sent: string, code: string | undefined, sender: number | null): Promise<void> =>
  refuseToken({ getToken, clearToken }, sent, code, sender);

/**
 * L212.1: an answer that arrives for a session that is gone is thrown away here, once, so nothing written after it
 * (a cache, a queue, a screen's state) ever runs under the next person.
 */
export async function assertSameSession(token: string | null, sender: number | null): Promise<void> {
  if (!token) return;
  if (token === (await getToken()) && (sender === null || sender === getOwner())) return;
  throw new ApiError(0, 'session_changed', 'Cannot reach the server. Check your connection and try again.');
}

/** L212.3: a sign-in answer without a token or a user (a captive portal's page) is no connection. */
export function assertSignedIn(data: unknown): void {
  const { token, user } = (data ?? {}) as { token?: unknown; user?: { id?: unknown } };
  if (typeof token === 'string' && token !== '' && typeof user?.id === 'number') return;
  throw new ApiError(0, 'network', 'Cannot reach the server. Check your connection and try again.');
}

const unreachable = () => new ApiError(0, 'network', 'Cannot reach the server. Check your connection and try again.');

/** An upload or a PDF or Excel download: its own time limit, and no connection is status 0 as everywhere. */
export async function transfer<T>(run: (signal: AbortSignal) => Promise<T>): Promise<T> {
  try {
    return await withTimeLimit(TRANSFER_MS, run);
  } catch (error) {
    throw error instanceof ApiError ? error : unreachable();
  }
}

export async function api<T = unknown>(path: string, options: Options = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', ...appHeaders() };
  if (options.body !== undefined) headers['Content-Type'] = 'application/json';
  let token: string | null = null;
  const sender = getOwner();
  if (options.auth !== false) {
    token = await getToken();
    if (token) headers.Authorization = `Bearer ${token}`;
  }

  let response: Response;
  let payload: Record<string, unknown> = {};
  try {
    ({ response, payload } = await withTimeLimit(REQUEST_MS, async (signal) => {
      const answer = await fetch(`${API_BASE}/${path.replace(/^\//, '')}`, {
        method: options.method ?? 'GET',
        headers,
        body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
        signal,
      });
      // A non-JSON page (a proxy or a server crash) reads as empty.
      const read = (await answer.json().catch(() => ({}))) as Record<string, unknown>;
      return { response: answer, payload: read };
    }));
  } catch {
    throw unreachable();
  }

  // Backend envelope (bootstrap/app.php): { error: { code, message, details } }.
  const err = (payload.error ?? {}) as { code?: string; message?: string; details?: unknown };
  const requestId = response.ok ? undefined : requestIdOf(response.headers);
  if (!response.ok) noteRefusal(response.status, err.code, String(err.message ?? ''), err.details, appIdentity().client);

  if (response.status === 401) {
    // L205, L207: a refused token ends the session (a closed account's data goes too); a refused sign-in
    // attempt says nothing about the stored one.
    if (token) await refuseToken({ getToken, clearToken }, token, err.code, sender, detail(err.details, 'reason'));
    else if (options.auth !== false) await refuseUnsigned({ getToken, clearToken }, sender);
    throw new ApiError(401, String(err.code ?? 'unauthenticated'), String(err.message ?? 'Please sign in again.'), undefined, err.details, requestId);
  }
  if (response.status === 422) {
    // details is [{field, message}] — fold into {field: messages[]} for field errors.
    const fields: Record<string, string[]> = {};
    if (Array.isArray(err.details)) {
      for (const d of err.details) {
        if (d && typeof d === 'object' && ('field' in d || 'path' in d)) {
          const rec = d as { field?: string; path?: string; message: string };
          (fields[rec.field ?? rec.path ?? '_'] ??= []).push(rec.message);
        }
      }
    }
    throw new ApiError(422, String(err.code ?? 'validation'), String(err.message ?? 'Please check the highlighted fields.'), fields, err.details, requestId);
  }
  if (!response.ok) {
    // D76: a temporary password is in force; the auth provider sends the user to "Choose a new password".
    if (isPasswordChangeRequired(response.status, err.code) && (await getToken()) === token && getOwner() === sender) emitPasswordChangeRequired();
    // L238.4: the session is restricted until the second step is set up.
    if (isEnrolmentRequired(response.status, err.code) && (await getToken()) === token && getOwner() === sender) emitSecondStepEnrolmentRequired();
    throw new ApiError(
      response.status,
      String(err.code ?? 'error'),
      String(err.message ?? 'Something went wrong. Please try again.'),
      undefined,
      err.details,
      requestId,
    );
  }
  if (!options.anySession) await assertSameSession(token, sender);
  return payload as T;
}
