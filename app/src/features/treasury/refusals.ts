/**
 * The treasury refusals an action can meet, in the app's words (L317.6): ending a declined assignment, marking a period
 * with a week still open, and anything that would reopen an audited period (a week's return, sign-off, draft, save and
 * send). Pure; null for any other error, which keeps the server's own message.
 */
export type Refusal = { key: string; values?: Record<string, unknown> };

export function refusal(error: unknown): Refusal | null {
  const { code, details } = (error ?? {}) as { code?: string; details?: { count?: number; by?: string; submission_ids?: number[] } };
  if (code === 'assignment_closed') return { key: 'p11.refused.assignment_closed' };
  if (code === 'weeks_open') return { key: 'p11.refused.weeks_open', values: { count: details?.count ?? details?.submission_ids?.length ?? 1 } };
  if (code === 'period_audited') {
    // L320.3: the auditor's account may be gone, and their name with it.
    return details?.by ? { key: 'p11.refused.period_audited', values: { name: details.by } } : { key: 'p11.refused.period_audited_unnamed' };
  }
  return null;
}

/** The reports a `409 weeks_open` waits for (L319.6). */
export function waitingReports(error: unknown): number[] {
  const { code, details } = (error ?? {}) as { code?: string; details?: { submission_ids?: number[] } };
  return code === 'weeks_open' ? (details?.submission_ids ?? []) : [];
}

export function refusalText(error: unknown, say: (key: string, values?: Record<string, unknown>) => string): string | null {
  const r = refusal(error);
  return r ? say(r.key, r.values) : null;
}
