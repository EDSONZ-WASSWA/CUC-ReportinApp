import { Platform } from 'react-native';

import { API_BASE, ApiError, tokenRefused, transfer } from '../../lib/api';
import { askSession } from '../../lib/askSession';
import { exportPath, removeExport } from '../../lib/exportsFolder';
import { getToken } from '../../lib/storage';

/**
 * Downloads an authenticated export (PDF/Excel).
 * Web: fetch → blob → object URL → anchor click.
 * Native: expo-file-system download + expo-sharing sheet.
 */
export async function downloadExport(path: string, filename: string): Promise<void> {
  // L216.3: the file belongs to the session that asked for it.
  const asked = await askSession(getToken);
  const headers: Record<string, string> = asked.token ? { Authorization: `Bearer ${asked.token}` } : {};
  const url = `${API_BASE}/${path.replace(/^\//, '')}`;
  const refused = async (status: number, body: () => Promise<unknown>): Promise<ApiError> => {
    if (status === 401 && asked.token) {
      const code = ((await body().catch(() => null)) as { error?: { code?: string } } | null)?.error?.code;
      await tokenRefused(asked.token, code, asked.owner);
    }
    return new ApiError(status, 'export_failed', `Export failed (${status})`);
  };
  const changed = () => new ApiError(0, 'session_changed', 'Cannot reach the server. Check your connection and try again.');

  if (Platform.OS === 'web') {
    const blob = await transfer(async (signal) => {
      const res = await fetch(url, { headers, signal });
      if (!res.ok) throw await refused(res.status, () => res.json());
      return res.blob();
    });
    if (!(await asked.unchanged())) throw changed();
    const objectUrl = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = objectUrl;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(objectUrl), 10_000);
    return;
  }

  const FileSystem = await import('expo-file-system/legacy');
  const Sharing = await import('expo-sharing');
  const target = await exportPath(filename);
  try {
    const result = await transfer(() => FileSystem.downloadAsync(url, target, { headers }));
    if (result.status !== 200) throw await refused(result.status, async () => JSON.parse(await FileSystem.readAsStringAsync(result.uri)));
    if (!(await asked.unchanged())) throw changed();
    if (await Sharing.isAvailableAsync()) await Sharing.shareAsync(result.uri);
  } finally {
    await removeExport(target);
  }
}
