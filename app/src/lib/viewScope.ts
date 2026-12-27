/**
 * Which view a user sees on Home and Reports (L177), pure.
 * - A zone leader who also has a district posting switches between "My district" and "My zone".
 * - A station director has the station view only, labelled "Station" (D38).
 * - A zone leader with no district is in the zone view and has no switch.
 */
export type ScopeUser = {
  postings?: { position: string }[];
  zone_leaderships?: { type?: 'zone' | 'station' | string }[];
};

export type ViewKind = {
  /** Show the "My district / My zone" switch. */
  dual: boolean;
  /** The station view only, no district view and no fill rights. */
  station: boolean;
  hasDistrict: boolean;
  /** The view the user starts in. */
  start: 'district' | 'zone';
};

const DISTRICT_POSITIONS = ['district_pastor', 'associate_pastor'];

export function viewKind(user: ScopeUser | null | undefined): ViewKind {
  const hasDistrict = (user?.postings ?? []).some((p) => DISTRICT_POSITIONS.includes(p.position));
  const leaderships = user?.zone_leaderships ?? [];
  const isLeader = leaderships.length > 0;
  const station = isLeader && !hasDistrict && leaderships.every((l) => l.type === 'station');
  return {
    dual: isLeader && hasDistrict,
    station,
    hasDistrict,
    start: hasDistrict ? 'district' : 'zone',
  };
}
