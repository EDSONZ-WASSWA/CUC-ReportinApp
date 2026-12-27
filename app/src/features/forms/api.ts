/** Server-state hooks for the reporting flow (react-query). */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api, API_BASE, ApiError } from '../../lib/api';
import { getToken } from '../../lib/storage';
import { cacheGet, cacheKeys, cachePut } from '../../offline/cache';
import { upgradeSubmission } from './upgradeSubmission';
import type { EditReview } from './EditReviewSheet';
import type { FieldChange } from './historyChanges';
import type { MyFormItem, MyFormsMeta, PreviewResult, Submission } from './types';

const myFormsQuery = (includePast: boolean) => ({
  queryKey: ['my-forms', includePast] as const,
  queryFn: async () => {
    try {
      const d = await api<{ data: MyFormItem[]; meta?: MyFormsMeta }>(includePast ? 'my/forms?include_past=1' : 'my/forms');
      void cachePut(cacheKeys.myForms, d);
      return d;
    } catch (e) {
      if (e instanceof ApiError && e.status === 0) {
        const cached = await cacheGet<{ data: MyFormItem[]; meta?: MyFormsMeta }>(cacheKeys.myForms);
        if (cached) return cached;
      }
      throw e;
    }
  },
});

export function useMyForms(enabled = true, includePast = false) {
  return useQuery({ ...myFormsQuery(includePast), enabled, select: (d) => d.data });
}

/** Configured reminder offsets from the same cached my/forms response. */
export function useMyFormsMeta(enabled = true) {
  return useQuery({ ...myFormsQuery(false), enabled, select: (d) => d.meta });
}

export function useSubmission(id: number | null) {
  return useQuery({
    queryKey: ['submission', id],
    enabled: id != null,
    // Status changes externally (an officer returns a report, a co-editor's
    // merge lands) — never serve a cached copy on mount.
    staleTime: 0,
    queryFn: async () => {
      try {
        const d = await api<{ submission: Submission }>(`submissions/${id}`);
        void cachePut(cacheKeys.submission(id!), d);
        return d;
      } catch (e) {
        if (e instanceof ApiError && e.status === 0) {
          const cached = await cacheGet<{ submission: Submission }>(cacheKeys.submission(id!));
          if (cached) return cached;
        }
        throw e;
      }
    },
    // The API sends v2; an offline-cached older copy is upgraded here (no-op on v2).
    select: (d) => upgradeSubmission(d.submission),
  });
}

export { upgradeSubmission };

export type PollResult =
  | { notModified: true }
  | { notModified: false; submission: Submission; etag: string | null };

/** Shared-draft poll — If-None-Match → 304 short-circuit (spec: 15s while open). */
export async function pollSubmission(id: number, etag: string | null): Promise<PollResult> {
  const token = await getToken();
  const res = await fetch(`${API_BASE}/submissions/${id}`, {
    headers: {
      Accept: 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(etag ? { 'If-None-Match': etag } : {}),
    },
  });
  if (res.status === 304) return { notModified: true };
  if (!res.ok) throw new ApiError(res.status, 'poll_failed', `Poll failed (${res.status})`);
  const body = (await res.json()) as { submission: Submission };
  void cachePut(cacheKeys.submission(id), body);
  return { notModified: false, submission: upgradeSubmission(body.submission), etag: res.headers.get('ETag') };
}

export function useDraft() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ formKey, periodId }: { formKey: string; periodId: number }) =>
      api<{ submission: Submission }>(`forms/${formKey}/periods/${periodId}/draft`, { method: 'POST', body: {} }),
    onSuccess: (d) => qc.setQueryData(['submission', d.submission.id], { submission: upgradeSubmission(d.submission) }),
  });
}

export type SaveInput = {
  id: number;
  answers: Record<string, unknown>;
  na_flags?: Record<string, unknown>;
  changed_paths?: string[];
  base_version?: number;
  /** D45, P5R-03: the number of the form version the answers were filled against (online and queued saves). */
  form_version?: number;
  /** Paths re-sent after the user chose in a draft_conflict (D66). */
  resolved_paths?: string[];
};

export function useSave() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ id, ...body }: SaveInput) =>
      api<{ submission: Submission }>(`submissions/${id}`, { method: 'PUT', body }),
    onSuccess: (d) => qc.setQueryData(['submission', d.submission.id], { submission: d.submission }),
  });
}

export function usePreview() {
  return useMutation({
    mutationFn: (id: number) => api<PreviewResult>(`submissions/${id}/preview`, { method: 'POST', body: {} }),
  });
}

export function useSubmit() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ id, acknowledged_warnings, warning_notes }: {
      id: number;
      acknowledged_warnings?: string[];
      warning_notes?: Record<string, string>;
    }) => api<{ submission: Submission }>(`submissions/${id}/submit`, {
      method: 'POST',
      body: { acknowledged_warnings, warning_notes },
    }),
    onSuccess: (d) => {
      qc.setQueryData(['submission', d.submission.id], { submission: d.submission });
      void qc.invalidateQueries({ queryKey: ['my-forms'] });
      void qc.invalidateQueries({ queryKey: ['submissions'] });
    },
  });
}

export function useWorkflowAction(action: 'return' | 'received') {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ id, note }: { id: number; note?: string }) =>
      api<{ submission: Submission }>(`submissions/${id}/${action}`, { method: 'POST', body: { note } }),
    onSuccess: (d) => {
      qc.setQueryData(['submission', d.submission.id], { submission: d.submission });
      void qc.invalidateQueries({ queryKey: ['submission', d.submission.id] });
      void qc.invalidateQueries({ queryKey: ['revisions', d.submission.id] });
      void qc.invalidateQueries({ queryKey: ['changes', d.submission.id] });
      void qc.invalidateQueries({ queryKey: ['submissions'] });
      void qc.invalidateQueries({ queryKey: ['my-forms'] });
    },
  });
}

export function useRevisions(id: number | null) {
  return useQuery({
    queryKey: ['revisions', id],
    enabled: id != null,
    // Revision list changes externally (return/receive) — refetch on mount.
    staleTime: 0,
    queryFn: () =>
      api<{ data: { version: number; action: string; actor: { id: number; name: string } | null; note: string | null; created_at: string }[] }>(
        `submissions/${id}/revisions`,
      ),
    select: (d) => d.data,
  });
}

export type EditBody = {
  id: number; answers: Record<string, unknown>; changed_paths: string[]; base_version?: number; na_flags?: Record<string, boolean>;
  acknowledged_warnings?: string[]; warning_notes?: Record<string, string>;
};

/** L182: the dry run of an edit: what would change and what blocks or warns (`POST submissions/{id}/edits`, `dry_run: true`). Saves nothing. */
export function useEditDryRun() {
  return useMutation({
    mutationFn: ({ id, ...body }: EditBody) =>
      api<EditReview>(`submissions/${id}/edits`, { method: 'POST', body: { ...body, dry_run: true } }),
  });
}

/** L194.11: the field changes of a report, for its History (`GET /submissions/{id}/changes`). */
export function useChanges(id: number | null, enabled = true) {
  return useQuery({
    queryKey: ['changes', id],
    enabled: id != null && enabled,
    staleTime: 0,
    retry: false,
    queryFn: () => api<{ data: FieldChange[] }>(`submissions/${id}/changes`),
    select: (d) => d.data,
  });
}

/** L176: edit a sent report inside its edit window (`POST submissions/{id}/edits`); the answers and the paths that changed. */
export function useEditSent() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ id, ...body }: EditBody) =>
      api<{ submission: Submission }>(`submissions/${id}/edits`, { method: 'POST', body }),
    onSuccess: (d) => {
      qc.setQueryData(['submission', d.submission.id], { submission: d.submission });
      void qc.invalidateQueries({ queryKey: ['submissions'] });
      void qc.invalidateQueries({ queryKey: ['revisions', d.submission.id] });
    },
  });
}

/** L176: after the window closed, ask for the report to be opened for editing (`POST submissions/{id}/edit-requests`). */
export function useRequestEdit() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ id, reason }: { id: number; reason: string }) =>
      api<unknown>(`submissions/${id}/edit-requests`, { method: 'POST', body: { reason } }),
    onSuccess: (_d, v) => {
      void qc.invalidateQueries({ queryKey: ['submission', v.id] });
      void qc.invalidateQueries({ queryKey: ['submissions'] });
    },
  });
}
