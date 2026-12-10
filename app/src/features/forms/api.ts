/** Server-state hooks for the reporting flow (react-query). */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '../../lib/api';
import type { MyFormItem, PreviewResult, Submission } from './types';

export function useMyForms() {
  return useQuery({
    queryKey: ['my-forms'],
    queryFn: () => api<{ data: MyFormItem[] }>('my/forms'),
    select: (d) => d.data,
  });
}

export function useSubmission(id: number | null) {
  return useQuery({
    queryKey: ['submission', id],
    enabled: id != null,
    queryFn: () => api<{ submission: Submission }>(`submissions/${id}`),
    select: (d) => d.submission,
  });
}

export function useDraft() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ formKey, periodId }: { formKey: string; periodId: number }) =>
      api<{ submission: Submission }>(`forms/${formKey}/periods/${periodId}/draft`, { method: 'POST', body: {} }),
    onSuccess: (d) => qc.setQueryData(['submission', d.submission.id], { submission: d.submission }),
  });
}

export type SaveInput = {
  id: number;
  answers: Record<string, unknown>;
  na_flags?: Record<string, unknown>;
  changed_paths?: string[];
  base_version?: number;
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

export function useWorkflowAction(action: 'return' | 'received' | 'reopen') {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ id, note }: { id: number; note?: string }) =>
      api<{ submission: Submission }>(`submissions/${id}/${action}`, { method: 'POST', body: { note } }),
    onSuccess: (d) => {
      qc.setQueryData(['submission', d.submission.id], { submission: d.submission });
      void qc.invalidateQueries({ queryKey: ['submissions'] });
      void qc.invalidateQueries({ queryKey: ['my-forms'] });
    },
  });
}

export function useRevisions(id: number | null) {
  return useQuery({
    queryKey: ['revisions', id],
    enabled: id != null,
    queryFn: () =>
      api<{ data: { version: number; action: string; actor: { id: number; name: string } | null; note: string | null; created_at: string }[] }>(
        `submissions/${id}/revisions`,
      ),
    select: (d) => d.data,
  });
}
