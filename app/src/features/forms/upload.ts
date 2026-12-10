import { Platform } from 'react-native';

import { API_BASE, ApiError } from '../../lib/api';
import { getToken } from '../../lib/storage';

/**
 * Picks a photo (camera roll/camera on native, file dialog on web), compresses
 * to ~1MB via expo-image-manipulator on native, and uploads it as a multipart
 * attachment. Uploads are online-only — callers gate with isOnline().
 */
export async function pickAndUploadAttachment(submissionId: number, fieldKey: string): Promise<{ id: number }> {
  if (Platform.OS === 'web') {
    const file = await pickFileWeb();
    if (!file) throw new ApiError(0, 'cancelled', 'No file chosen');
    return upload(submissionId, fieldKey, file);
  }

  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const ImagePicker = require('expo-image-picker') as typeof import('expo-image-picker');
  const result = await ImagePicker.launchImageLibraryAsync({
    mediaTypes: ['images'],
    quality: 0.8,
    allowsEditing: false,
  });
  if (result.canceled || !result.assets[0]) throw new ApiError(0, 'cancelled', 'No photo chosen');

  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const Manipulator = require('expo-image-manipulator') as typeof import('expo-image-manipulator');
  const compressed = await Manipulator.manipulateAsync(
    result.assets[0].uri,
    [{ resize: { width: 1600 } }],
    { compress: 0.7, format: Manipulator.SaveFormat.JPEG },
  );

  const uri = compressed.uri;
  const name = uri.split('/').pop() ?? 'photo.jpg';
  return upload(submissionId, fieldKey, { uri, name, type: 'image/jpeg' });
}

function pickFileWeb(): Promise<File | null> {
  return new Promise((resolve) => {
    const input = document.createElement('input');
    input.type = 'file';
    input.accept = 'image/jpeg,image/png,application/pdf';
    input.onchange = () => resolve(input.files?.[0] ?? null);
    input.oncancel = () => resolve(null);
    input.click();
  });
}

async function upload(
  submissionId: number,
  fieldKey: string,
  file: File | { uri: string; name: string; type: string },
): Promise<{ id: number }> {
  const token = await getToken();
  const body = new FormData();
  body.append('field_key', fieldKey);
  // RN FormData accepts {uri,name,type}; web accepts a real File.
  body.append('file', file as unknown as Blob);

  const res = await fetch(`${API_BASE}/submissions/${submissionId}/attachments`, {
    method: 'POST',
    headers: { Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body,
  });
  const json = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new ApiError(res.status, json?.error?.code ?? 'upload_failed', json?.error?.message ?? `Upload failed (${res.status})`);
  }
  return json.attachment;
}
