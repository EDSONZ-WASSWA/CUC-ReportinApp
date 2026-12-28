/**
 * Which view a user sees on Home and Reports (L177, L198), pure.
 * - A zone leader who also has a district posting switches between "My district" and "My zone".
 * - A station director has the station view only, labelled "Station" (D38).
 * - A zone leader with no district is in the zone view and has no switch.
 * - A departmental director who is also a pastor or a zone leader gets "My department" beside them (L198);
 *   a director with no other posting is in the department view and has no switch.
 */
export type ScopeUser = {
  postings?: { position: string }[];
  zone_leaderships?: { type?: 'zone' | 'station' | string }[];
  all_postings?: { unit: { kind: string } | null }[];
};

export type ViewScope = 'district' | 'zone' | 'department';

export type ViewKind = {
  /** Show the view switch. */
  dual: boolean;
  /** The station view only, no district view and no fill rights. */
  station: boolean;
  hasDistrict: boolean;
  /** The views the switch offers, in the server's order (`context.views`). */
  views: ViewScope[];
  /** The view the user starts in. */
  start: ViewScope;
};

const DISTRICT_POSITIONS = ['district_pastor', 'associate_pastor'];

export function viewKind(user: ScopeUser | null | undefined): ViewKind {
  const hasDistrict = (user?.postings ?? []).some((p) => DISTRICT_POSITIONS.includes(p.position));
  const leaderships = user?.zone_leaderships ?? [];
  const isLeader = leaderships.length > 0;
  const hasDepartment = (user?.all_postings ?? []).some((p) => p.unit?.kind === 'department');
  const station = isLeader && !hasDistrict && leaderships.every((l) => l.type === 'station');
  const views: ViewScope[] = [];
  if (hasDistrict) views.push('district');
  if (isLeader) views.push('zone');
  if (hasDepartment) views.push('department');
  return {
    dual: views.length > 1,
    station,
    hasDistrict,
    views,
    start: views[0] ?? 'zone',
  };
}
