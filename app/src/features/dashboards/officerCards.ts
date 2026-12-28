/** What the officer Home shows (L223), pure: the cards in order, their words, and the bars of the place. */
import type { Dashboard, Kpi, PlaceLevel } from './api';

export const OFFICER_CARDS = ['membership', 'tithe', 'reports_submitted', 'baptisms'] as const;
export type OfficerCardKey = (typeof OFFICER_CARDS)[number];

/** The words under a card's figure: the place it covers, and whether there is a figure at all. */
export function placeLine(kpi: Pick<Kpi, 'place'>): { key: string; vars?: Record<string, string> } | null {
  const place = kpi.place;
  if (!place) return null;
  if (place.type === 'conference') return { key: 'dashboard.place_conference' };
  return { key: `dashboard.place_${place.type}`, vars: { name: place.name ?? '' } };
}

/** L235.2: the target is set per quarter, so a month's card names the quarter its target line counts. */
export const targetKey = (window: 'year' | 'quarter' | 'month'): string =>
  (window === 'month' ? 'dashboard.target_progress_quarter' : 'dashboard.target_progress');

export const unavailable = (kpi: Pick<Kpi, 'available'>): boolean => kpi.available === false;

export type PlaceBar = { id: number; label: string; received?: number; remitted?: number; membership?: number };
export type PlaceBars = { by: 'zone' | 'district' | 'church'; tithe: PlaceBar[]; membership: PlaceBar[] } | null;

/** Bars follow the place: by zone, by district, by church; one church has its own trend only. */
export function placeBars(data: Dashboard | undefined): PlaceBars {
  if (!data) return null;
  const level: PlaceLevel = data.context?.level ?? 'conference';
  const members = <T extends { membership: number }>(rows: T[] | undefined) => (rows ?? []).filter((r) => r.membership > 0);
  if (level === 'conference') {
    return {
      by: 'zone',
      tithe: (data.tithe_by_zone ?? []).map((z) => ({ id: z.zone_id, label: z.code, received: z.received, remitted: z.remitted })),
      membership: members(data.membership_by_zone).map((z) => ({ id: z.zone_id, label: z.code, membership: z.membership })),
    };
  }
  if (level === 'zone') {
    return {
      by: 'district',
      tithe: (data.tithe_by_district ?? []).map((d) => ({ id: d.district_id, label: d.name, received: d.received, remitted: d.remitted })),
      membership: members(data.membership_by_district).map((d) => ({ id: d.district_id, label: d.name, membership: d.membership })),
    };
  }
  if (level === 'district') {
    return {
      by: 'church',
      tithe: (data.tithe_by_church ?? []).map((c) => ({ id: c.church_id, label: c.name, received: c.received, remitted: c.remitted })),
      membership: members(data.membership_by_church).map((c) => ({ id: c.church_id, label: c.name, membership: c.membership })),
    };
  }
  return null;
}
