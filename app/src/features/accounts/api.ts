/**
 * `/admin/users*`, `/admin/postings*`, `/admin/edit-requests*` and `/staff/account-changes`
 * (API_CONTRACT "Phase 9", Accounts and Postings and edit requests).
 */
import { useInfiniteQuery, useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '../../lib/api';
import { postingsQuery, userQuery, type HolderQuery, type Paged, type RoleOption, type SecondStepFlags, type UserFilters } from './model';

export type UserRow = {
  id: number;
  name: string;
  email: string | null;
  phone: string | null;
  status: string;
  roles: string[];
  district: string | null;
  zone: string | null;
  last_login_at: string | null;
  last_activity_at?: string | null;
  suspended_until?: string | null;
  second_step?: SecondStepFlags;
  locked?: boolean;
  privileged?: boolean;
  can?: { manage: boolean };
};

export type UserPosting = {
  id: number;
  post_type?: string;
  district: string | null;
  zone: string | null;
  church: string | null;
  position: string;
  status: string;
  starts_on: string | null;
  ends_on: string | null;
};

export type UserDetail = UserRow & {
  postings?: UserPosting[];
  departments?: { key: string; name: string }[];
  suspension_reason?: string | null;
  password_temporary_until?: string | null;
};

export type DeviceSession = {
  id: number;
  client: 'web' | 'ios' | 'android';
  label: string | null;
  ip_hint: string | null;
  created_at: string;
  last_used_at: string | null;
  expires_at: string;
};

export type Security = {
  status: string;
  suspended_until: string | null;
  last_login_at: string | null;
  last_activity_at: string | null;
  lockout: { locked: boolean; until: string | null; level: number; second_step_locked_until: string | null };
  second_step: { required: boolean; enabled: boolean; confirmed_at: string | null; recovery_codes_left: number; email_fallback_blocked_until: string | null };
  sessions: DeviceSession[];
  recent_sign_ins: { at: string; result: 'success' | 'failed' | 'locked'; method: string | null; client: string | null; label: string | null; ip_hint: string | null; new_device: boolean }[];
};

export function useUserList(filters: UserFilters) {
  return useQuery({
    queryKey: ['admin-users', filters],
    queryFn: () => api<Paged<UserRow>>(`admin/users?${userQuery(filters)}`),
    placeholderData: (previous) => previous,
  });
}

export function useFormOptions() {
  return useQuery({
    queryKey: ['admin-user-form-options'],
    queryFn: () => api<{ roles: RoleOption[] }>('admin/users/form-options'),
    select: (d) => d.roles,
    staleTime: 300_000,
  });
}

export function useUser(id: number | null) {
  return useQuery({
    queryKey: ['admin-user', id],
    enabled: id !== null,
    queryFn: () => api<{ user: UserDetail }>(`admin/users/${id}`),
    select: (d) => d.user,
  });
}

export function useSecurity(id: number | null) {
  return useQuery({
    queryKey: ['admin-user-security', id],
    enabled: id !== null,
    queryFn: () => api<Security>(`admin/users/${id}/security`),
  });
}

/** Every account or posting write; the lists and the person are asked again afterwards. */
export function useWrite<T = unknown>() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ path, method = 'POST', body }: { path: string; method?: 'POST' | 'PUT' | 'DELETE'; body?: unknown }) => api<T>(path, { method, body }),
    onSettled: () => {
      for (const key of ['admin-users', 'admin-user', 'admin-user-security', 'admin-postings', 'admin-to-fix', 'admin-holders', 'admin-edit-requests', 'admin-dept-members', 'admin-zone-leaders', 'admin-assistants']) {
        void qc.invalidateQueries({ queryKey: [key] });
      }
    },
  });
}

export type Named = { id: number; name: string };

export type PostingRow = {
  id: number;
  user: Named | null;
  post_type: string;
  position: string;
  district: Named | null;
  church: Named | null;
  zone: Named | null;
  unit: (Named & { key: string; kind: string }) | null;
  status: string;
  starts_on: string | null;
  ends_on: string | null;
};

export type ToFixRow = {
  post_type: string;
  target: Named;
  position: string;
  holders: number;
  expected: number;
  code: string;
  posting_id?: number;
  postings?: { id: number; user: (Named & { status: string }) | null; starts_on: string | null }[];
};

export function usePostings(filters: Record<string, string | number | undefined>) {
  return useQuery({
    queryKey: ['admin-postings', filters],
    queryFn: () => api<Paged<PostingRow>>(`admin/postings?${postingsQuery(filters)}`),
    placeholderData: (previous) => previous,
  });
}

export function useToFix(enabled: boolean) {
  return useQuery({
    queryKey: ['admin-to-fix'],
    enabled,
    queryFn: () => api<{ data: ToFixRow[] }>('admin/postings/to-fix'),
    select: (d) => d.data,
  });
}

/** Who holds each of the posts now, for the warning before saving (D31). */
export function useHolders(queries: HolderQuery[], enabled: boolean) {
  return useQueries({
    queries: queries.map((q) => ({
      queryKey: ['admin-holders', q],
      enabled,
      queryFn: () => api<Paged<PostingRow>>(`admin/postings?${postingsQuery({ ...q, status: 'active', per_page: 10 })}`),
    })),
    combine: (results) => results.flatMap((r) => r.data?.data ?? []),
  });
}

export type EditRequestRow = {
  id: number;
  status: string;
  form: string | null;
  form_display_name?: string | null;
  period: string | null;
  subject: string | null;
  reference_no?: string | null;
  requester: Named | null;
  reason: string;
  requested_at: string | null;
  decided_at: string | null;
  grant_ends_at: string | null;
  decided_by?: Named | null;
  decision_note?: string | null;
  grant_hours?: number | null;
  ended_early?: boolean;
};

export function useEditRequests(status: string, page: number) {
  return useQuery({
    queryKey: ['admin-edit-requests', status, page],
    queryFn: () => api<Paged<EditRequestRow>>(`admin/edit-requests?status=${status}&page=${page}`),
    placeholderData: (previous) => previous,
  });
}

export type AccountChange = {
  id: number;
  at: string;
  change: string;
  account: Named & { roles: string[] };
  by: Named | null;
  posting: { post_type: string; position: string; target: string | Named | null } | null;
};

export function useAccountChanges(enabled: boolean) {
  return useInfiniteQuery({
    queryKey: ['account-changes'],
    enabled,
    initialPageParam: 1,
    queryFn: ({ pageParam }) => api<Paged<AccountChange>>(`staff/account-changes?days=30&page=${pageParam}`),
    getNextPageParam: (last) => (last.meta && last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined),
  });
}
