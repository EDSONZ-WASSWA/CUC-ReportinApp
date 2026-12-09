import Constants from 'expo-constants';
import { Platform } from 'react-native';

import { clearToken, getToken } from './storage';

/**
 * Base URL of the Laravel API. Overridable per build in app.json extra.apiBaseUrl;
 * in development it defaults to the host machine of the Metro bundler so a phone on
 * the same network reaches `php artisan serve --host 0.0.0.0`.
 */
function resolveBaseUrl(): string {
  const configured = (Constants.expoConfig?.extra as { apiBaseUrl?: string } | undefined)?.apiBaseUrl;
  if (configured) return configured.replace(/\/$/, '');

  if (__DEV__) {
    const hostUri = Constants.expoConfig?.hostUri;
    const host = hostUri?.split(':')[0];
    if (host && host !== 'localhost' && host !== '127.0.0.1') {
      return `http://${host}:8000/api/v1`;
    }
    return Platform.OS === 'android' ? 'http://10.0.2.2:8000/api/v1' : 'http://127.0.0.1:8000/api/v1';
  }
  return 'https://cuc.example.com/api/v1';
}

export const API_BASE = resolveBaseUrl();

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string,
    message: string,
    public fields?: Record<string, string[]>,
  ) {
    super(message);
  }
}

type Options = {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
  body?: unknown;
  auth?: boolean;
};

export async function api<T = unknown>(path: string, options: Options = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (options.body !== undefined) headers['Content-Type'] = 'application/json';
  if (options.auth !== false) {
    const token = await getToken();
    if (token) headers.Authorization = `Bearer ${token}`;
  }

  let response: Response;
  try {
    response = await fetch(`${API_BASE}/${path.replace(/^\//, '')}`, {
      method: options.method ?? 'GET',
      headers,
      body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
    });
  } catch {
    throw new ApiError(0, 'network', 'Cannot reach the server. Check your connection and try again.');
  }

  let payload: Record<string, unknown> = {};
  try {
    payload = (await response.json()) as Record<string, unknown>;
  } catch {
    // non-JSON error page (e.g. a proxy or server crash)
  }

  if (response.status === 401) {
    await clearToken();
    throw new ApiError(401, String(payload.code ?? 'unauthenticated'), String(payload.message ?? 'Please sign in again.'));
  }
  if (response.status === 422) {
    const errors = (payload.errors ?? {}) as Record<string, string[]>;
    const first = Object.values(errors)[0]?.[0];
    throw new ApiError(422, 'validation', first ?? String(payload.message ?? 'Please check the highlighted fields.'), errors);
  }
  if (!response.ok) {
    throw new ApiError(
      response.status,
      String(payload.code ?? 'error'),
      String(payload.message ?? 'Something went wrong. Please try again.'),
    );
  }
  return payload as T;
}
