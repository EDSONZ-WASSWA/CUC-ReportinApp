/**
 * Which view a user sees on Home and Reports (L177, L198), pure.
 * - A zone leader who also has a district posting switches between "My district" and "My zone".
 * - A station director has the station view only, labelled "Station" (D38).
 * - A zone leader with no district is in the zone view and has no switch.
 * - A departmental director who is also a pastor or a zone leader gets "My department" beside them (L198);
 *   a director with no other posting is in the department view and has no switch.
 *
 * The switch itself comes from `views` of `GET /me` (L203.6, L204), the same list as the dashboard's
 * `context.views`: the server counts delegations and acting roles, so the app never offers a view the server
 * then refuses. The postings give the station label, and the view to start in when `/me` has no `views`.
 */
export type ScopeUser = {
  postings?: { position: string }[];
  zone_leaderships?: { type?: 'zone' | 'station' | string }[];
  all_postings?: { unit: { kind: string } | null }[];
  views?: string[];
};

export type ViewScope = 'district' | 'zone' | 'department';

export type ViewKind = {
  /** Show the view switch. */
  dual: boolean;
  /** The station view only, no district view and no fill rights. */
  station: boolean;
  hasDistrict: boolean;
  /** The views the switch offers, in the server's order (`/me` `views`); empty without that list. */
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
  const views = (user?.views ?? []).filter((v): v is ViewScope => v === 'district' || v === 'zone' || v === 'department');
  const guess: ViewScope = hasDistrict ? 'district' : isLeader ? 'zone' : hasDepartment ? 'department' : 'zone';
  return {
    dual: views.length > 1,
    station,
    hasDistrict,
    views,
    start: views[0] ?? guess,
  };
}
