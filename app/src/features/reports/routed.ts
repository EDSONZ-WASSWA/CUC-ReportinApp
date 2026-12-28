/** The routed cards of an officer's My Reports (L224), pure: `GET /reports/routed` to what the screen draws. */
import type { LatestReport } from '../dashboards/api';

export type RoutedCounts = { expected: number; sent: number; late: number; not_submitted: number; not_due: number; waived: number; returned: number };

export type RoutedCard = {
  form: { key: string; title: string; display_name?: string | null; cycle: string };
  /** Null when the office receives the whole report. */
  sections: string[] | null;
  period: { id: number; label: string; due_on: string; ends_on: string } | null;
  counts: RoutedCounts;
  latest: Omit<LatestReport, 'form'>[];
};

export type RoutedOffice = {
  unit: { id: number; key: string; name: string; kind: string };
  owns_published_form: boolean;
  cards: RoutedCard[];
};

export type Routed = { offices: RoutedOffice[] };

export type RoutedItem =
  | { kind: 'card'; key: string; office: string; card: RoutedCard }
  /** L224.2: the office owns no published form yet; it follows the data, so it goes away by itself. */
  | { kind: 'not_ready'; key: string; office: string };

export function routedItems(offices: readonly RoutedOffice[]): RoutedItem[] {
  return offices.flatMap((o): RoutedItem[] => [
    ...o.cards.map((card): RoutedItem => ({ kind: 'card', key: `${o.unit.id}-${card.form.key}`, office: o.unit.name, card })),
    ...(o.owns_published_form ? [] : [{ kind: 'not_ready', key: `${o.unit.id}-not-ready`, office: o.unit.name } as RoutedItem]),
  ]);
}

/** The counts of a card in the order shown. Lateness is on screen only (D53). */
export const COUNT_ORDER = ['expected', 'sent', 'late', 'not_submitted', 'not_due', 'waived', 'returned'] as const;

export const sectionList = (sections: string[] | null): string => (sections ?? []).map((s) => s.toUpperCase()).join(', ');
