const TOKEN_KEY = 'cuc.auth.token';

export async function getToken(): Promise<string | null> {
  try {
    return window.localStorage.getItem(TOKEN_KEY);
  } catch {
    return null;
  }
}

export async function setToken(token: string): Promise<void> {
  window.localStorage.setItem(TOKEN_KEY, token);
}

export async function clearToken(): Promise<void> {
  window.localStorage.removeItem(TOKEN_KEY);
}
