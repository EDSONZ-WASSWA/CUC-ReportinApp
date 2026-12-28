import { Platform } from 'react-native';

import { API_BASE, ApiError, transfer } from '../../lib/api';
import { getToken } from '../../lib/storage';

/**
 * Downloads an authenticated export (PDF/Excel).
 * Web: fetch → blob → object URL → anchor click.
 * Native: expo-file-system download + expo-sharing sheet.
 */
export async function downloadExport(path: string, filename: string): Promise<void> {
  const token = await getToken();
  const url = `${API_BASE}/${path.replace(/^\//, '')}`;

  if (Platform.OS === 'web') {
    const blob = await transfer(async (signal) => {
      const res = await fetch(url, { headers: token ? { Authorization: `Bearer ${token}` } : {}, signal });
      if (!res.ok) throw new ApiError(res.status, 'export_failed', `Export failed (${res.status})`);
      return res.blob();
    });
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
  const target = `${FileSystem.cacheDirectory}${filename}`;
  const result = await transfer(() => FileSystem.downloadAsync(url, target, {
    headers: token ? { Authorization: `Bearer ${token}` } : {},
  }));
  if (result.status !== 200) throw new ApiError(result.status, 'export_failed', `Export failed (${result.status})`);
  if (await Sharing.isAvailableAsync()) {
    await Sharing.shareAsync(result.uri);
  }
}
