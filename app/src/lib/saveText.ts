/**
 * Saves a short text as a file the user keeps: a download on the web, the share sheet on a phone (the copy in the
 * app's cache is removed once the sheet closes, L216.3). False when the phone cannot share files.
 */
import { Platform } from 'react-native';

import { exportPath, removeExport } from './exportsFolder';

export async function saveText(filename: string, contents: string): Promise<boolean> {
  if (Platform.OS === 'web') {
    const url = URL.createObjectURL(new Blob([contents], { type: 'text/plain;charset=utf-8' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 10_000);
    return true;
  }
  const FileSystem = await import('expo-file-system/legacy');
  const Sharing = await import('expo-sharing');
  if (!(await Sharing.isAvailableAsync())) return false;
  const target = await exportPath(filename);
  try {
    await FileSystem.writeAsStringAsync(target, contents);
    await Sharing.shareAsync(target, { mimeType: 'text/plain' });
    return true;
  } finally {
    await removeExport(target);
  }
}
