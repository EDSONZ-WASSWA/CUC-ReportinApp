/** `/me/second-step*` and `/me/sessions*` (API_CONTRACT "Phase 9", L238, L239). */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '../../lib/api';

export type SecondStepState = {
  required: boolean;
  enabled: boolean;
  method: 'totp' | null;
  confirmed_at: string | null;
  recovery_codes_left: number;
  email_fallback: { available: boolean; blocked_until: string | null };
  pending: { expires_at: string } | null;
};

export type TotpStart = { secret: string; otpauth_uri: string; qr_svg: string; expires_at: string };

export type Session = {
  id: number;
  client: 'web' | 'ios' | 'android';
  label: string | null;
  ip_hint: string | null;
  created_at: string;
  last_used_at: string | null;
  expires_at: string;
  current: boolean;
};

// Secrets and codes are asked for directly, never through a query: nothing keeps them in a cache.
export const startTotp = (current_password: string, code?: string) =>
  api<TotpStart>('me/second-step/totp', { method: 'POST', body: { current_password, ...(code ? { code } : {}) } });

export const confirmTotp = (code: string) =>
  api<{ recovery_codes: string[]; confirmed_at: string }>('me/second-step/totp/confirm', { method: 'POST', body: { code } });

export const newRecoveryCodes = (current_password: string, code: string) =>
  api<{ recovery_codes: string[] }>('me/second-step/recovery-codes', { method: 'POST', body: { current_password, code } });

export const turnOffSecondStep = (current_password: string, code: string) =>
  api('me/second-step', { method: 'DELETE', body: { current_password, code } });

export function useSecondStepState() {
  return useQuery({ queryKey: ['me-second-step'], queryFn: () => api<SecondStepState>('me/second-step') });
}

export function useSessions() {
  return useQuery({ queryKey: ['me-sessions'], queryFn: () => api<{ data: Session[] }>('me/sessions'), select: (d) => d.data });
}

/** One session by id, or every other one. */
export function useSignOutDevices() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (id: number | 'others') =>
      id === 'others' ? api('me/sessions/sign-out-others', { method: 'POST', body: {} }) : api(`me/sessions/${id}`, { method: 'DELETE' }),
    onSettled: () => void qc.invalidateQueries({ queryKey: ['me-sessions'] }),
  });
}
