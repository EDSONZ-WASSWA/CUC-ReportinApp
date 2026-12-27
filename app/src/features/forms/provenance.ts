/**
 * "Filled by … · Sent by … on …" (D24, L174), pure. Who filled comes from the save's `changed_paths`
 * (the server's `contributors`); who sent and when from `sent`; an edit after the first send adds "Edited by … on …".
 */
import type { Submission } from './types';

export type Provenance = {
  filledBy: string[];
  sentBy: string | null;
  sentAt: string | null;
  editedBy: string | null;
  editedAt: string | null;
};

export function provenance(s: Pick<Submission, 'contributors' | 'sent' | 'first_sent' | 'edited' | 'filled_by'>): Provenance {
  const names = (s.contributors ?? s.filled_by ?? []).map((c) => c.name).filter(Boolean);
  const first = s.first_sent ?? s.sent ?? null;
  return {
    filledBy: [...new Set(names)],
    sentBy: first?.by?.name ?? null,
    sentAt: first?.at ?? null,
    editedBy: s.edited?.by?.name ?? null,
    editedAt: s.edited?.at ?? null,
  };
}

export function hasProvenance(p: Provenance): boolean {
  return p.filledBy.length > 0 || p.sentBy != null || p.editedBy != null;
}
