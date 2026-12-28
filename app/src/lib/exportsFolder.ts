/**
 * L216.3: on a phone a downloaded report or table is written into its own folder of the cache, deleted once
 * the share sheet closes, and the folder is emptied at sign-out and at a wipe (a PDF can hold giving by name).
 * The web keeps no file of ours.
 */
import { Platform } from 'react-native';

import { onLeaveDevice } from './session';

const folder = async () => {
  const FileSystem = await import('expo-file-system/legacy');
  return { FileSystem, dir: `${FileSystem.cacheDirectory}exports/` };
};

/** The path to write `filename` to, with the folder made. */
export async function exportPath(filename: string): Promise<string> {
  const { FileSystem, dir } = await folder();
  await FileSystem.makeDirectoryAsync(dir, { intermediates: true });
  return `${dir}${filename}`;
}

export async function removeExport(uri: string): Promise<void> {
  const { FileSystem } = await folder();
  await FileSystem.deleteAsync(uri, { idempotent: true });
}

export async function emptyExports(): Promise<void> {
  if (Platform.OS === 'web') return;
  const { FileSystem, dir } = await folder();
  await FileSystem.deleteAsync(dir, { idempotent: true });
}

onLeaveDevice(emptyExports);
