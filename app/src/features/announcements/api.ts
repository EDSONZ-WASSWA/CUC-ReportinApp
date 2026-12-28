import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Platform } from 'react-native';

import { api, ApiError } from '../../lib/api';
import { compressPhoto } from '../../lib/image';
import { pickFileWeb, postFile } from '../admin/upload';
import {
  ATTACHMENT_TYPES, attachmentProblem, createFields, multipartFields, updateFields,
  type ComposeState, type InboxAnnouncement, type SentAnnouncement, type SentAction,
} from './model';

/** The inbox page: the server sends Laravel's flat paginator; `meta` is read too, should it move there. */
type InboxPage = { data: InboxAnnouncement[]; current_page?: number; last_page?: number; meta?: { current_page: number; last_page: number } };

export function useInbox() {
  return useInfiniteQuery({
    queryKey: ['announcements', 'inbox'],
    initialPageParam: 1,
    queryFn: ({ pageParam }) => api<InboxPage>(`announcements?page=${pageParam}`),
    getNextPageParam: (last, pages) => {
      const lastPage = last.meta?.last_page ?? last.last_page ?? 1;
      return pages.length < lastPage ? pages.length + 1 : undefined;
    },
  });
}

/** L203.5: one announcement, in the inbox item's shape; 404 when it is gone or hidden from the reader. */
export function useAnnouncement(id: number | undefined) {
  return useQuery({
    queryKey: ['announcements', 'one', id],
    queryFn: () => api<InboxAnnouncement>(`announcements/${id}`),
    enabled: id !== undefined,
    retry: false,
  });
}

export function useMarkAnnouncementRead() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (id: number) => api(`announcements/${id}/read`, { method: 'POST' }),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ['announcements'] }),
  });
}

export function useSent(page: number) {
  return useQuery({
    queryKey: ['admin-announcements', page],
    queryFn: () => api<{ data: SentAnnouncement[]; meta: { current_page: number; last_page: number; total: number } }>(`admin/announcements?page=${page}`),
  });
}

/** A chosen file: a browser File, or a photo on a phone (there is no document picker, so only photos there). */
export type Picked = { file: File | { uri: string; name: string; type: string }; name: string };

/** Picks the attachment; null when cancelled. Throws `invalid_file` or `file_too_large`. */
export async function pickAttachment(): Promise<Picked | null> {
  if (Platform.OS === 'web') {
    const file = await pickFileWeb(ATTACHMENT_TYPES);
    if (!file) return null;
    const problem = attachmentProblem(file);
    if (problem) throw new ApiError(422, problem === 'type' ? 'invalid_file' : 'file_too_large', 'File not accepted');
    return { file, name: file.name };
  }
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const ImagePicker = require('expo-image-picker') as typeof import('expo-image-picker');
  const result = await ImagePicker.launchImageLibraryAsync({ mediaTypes: ['images'], quality: 0.8, allowsEditing: false });
  if (result.canceled || !result.assets[0]) return null;
  const photo = await compressPhoto(result.assets[0].uri, 2000, 0.75);
  const name = photo.uri.split('/').pop() ?? 'photo.jpg';
  return { file: { uri: photo.uri, name, type: 'image/jpeg' }, name };
}

const useRefresh = () => {
  const qc = useQueryClient();
  return () => {
    void qc.invalidateQueries({ queryKey: ['admin-announcements'] });
    void qc.invalidateQueries({ queryKey: ['announcements'] });
    void qc.invalidateQueries({ queryKey: ['notifications'] });
  };
};

export function useCreateAnnouncement() {
  const refresh = useRefresh();
  return useMutation({
    mutationFn: (v: { state: ComposeState; publish: boolean; attachment: Picked | null }) => {
      const fields = createFields(v.state, v.publish);
      return v.attachment
        ? postFile('admin/announcements', 'attachment', v.attachment.file, multipartFields(fields))
        : api('admin/announcements', { method: 'POST', body: fields });
    },
    onSuccess: refresh,
  });
}

export function useUpdateAnnouncement() {
  const refresh = useRefresh();
  return useMutation({
    mutationFn: (v: { row: SentAnnouncement; state: ComposeState; attachment: Picked | null; removeAttachment: boolean }) => {
      const fields = updateFields(v.state, v.row, v.removeAttachment && !v.attachment);
      const path = `admin/announcements/${v.row.id}`;
      // With a file, PHP reads multipart only on POST, so the method travels in the body.
      return v.attachment
        ? postFile(path, 'attachment', v.attachment.file, { ...multipartFields(fields), _method: 'PUT' })
        : api(path, { method: 'PUT', body: fields });
    },
    onSuccess: refresh,
  });
}

export function useSentAction() {
  const refresh = useRefresh();
  return useMutation({
    mutationFn: ({ id, action }: { id: number; action: Exclude<SentAction, 'edit'> }) => (action === 'delete'
      ? api(`admin/announcements/${id}`, { method: 'DELETE' })
      : api(`admin/announcements/${id}/${action}`, { method: 'POST' })),
    onSuccess: refresh,
  });
}
