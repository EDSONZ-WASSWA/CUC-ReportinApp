import { useQuery } from '@tanstack/react-query';

import { api } from '../../lib/api';

/** GET me/summary — role-aware stat tiles for the profile hero. */
export type SummaryTile = { key: string; value: number | string; label_key: string };

export function useMySummary() {
  return useQuery({
    queryKey: ['me-summary'],
    queryFn: () => api<{ tiles: SummaryTile[] }>('me/summary'),
    select: (d) => d.tiles,
    staleTime: 60_000,
  });
}
