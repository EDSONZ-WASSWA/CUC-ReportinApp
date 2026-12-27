/**
 * "Filled by … · Sent by … on …" (D24, L174), pure. Who filled comes from the save's `changed_paths`
 * (the server's `contributors`); who sent and when from `sent` (the latest sender, L189; "first sent by" only when it differs); an edit after the first send adds "Edited by … on …".
 */
import type { Submission } from './types';

export type Provenance = {
  filledBy: string[];
  sentBy: string | null;
  sentAt: string | null;
  /** L189: set only when the first sender or date differs from the latest one. */
  firstBy: string | null;
  firstAt: string | null;
  editedBy: string | null;
  editedAt: string | null;
};

export function provenance(s: Pick<Submission, 'contributors' | 'sent' | 'first_sent' | 'edited' | 'filled_by'>): Provenance {
  const names = (s.contributors ?? s.filled_by ?? []).map((c) => c.name).filter(Boolean);
  const latest = s.sent ?? s.first_sent ?? null;
  const first = s.first_sent ?? null;
  const differs = !!first && !!latest && (first.by?.name !== latest.by?.name || first.at !== latest.at);
  return {
    filledBy: [...new Set(names)],
    sentBy: latest?.by?.name ?? null,
    sentAt: latest?.at ?? null,
    firstBy: differs ? first?.by?.name ?? null : null,
    firstAt: differs ? first?.at ?? null : null,
    editedBy: s.edited?.by?.name ?? null,
    editedAt: s.edited?.at ?? null,
  };
}

export function hasProvenance(p: Provenance): boolean {
  return p.filledBy.length > 0 || p.sentBy != null || p.editedBy != null;
}
