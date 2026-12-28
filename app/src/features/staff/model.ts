/** The staff list (L227), pure: its filters, its query and how a posting reads. */
type Named = { id: number; name: string } | null;

export type StaffPosting = {
  post_type: string; position: string; target: string | null;
  zone?: Named; district?: Named; church?: Named; unit?: { id: number; key: string; name: string } | null;
};

export type StaffMember = {
  id: number;
  name: string;
  /** Role keys; names come from the terms (`role.<key>`). */
  roles: string[];
  postings: StaffPosting[];
  phone: string | null;
  email: string | null;
};

export type StaffPage = { data: StaffMember[]; meta: { current_page: number; last_page: number; per_page: number; total: number } };

export type StaffFilters = { search: string; zoneId?: number; districtId?: number; role?: string };

/** The role keys `GET /staff?role=` takes (`App\Support\Access`). */
export const STAFF_ROLES = [
  'president', 'executive_secretary', 'executive_treasurer', 'officer_assistant', 'it_admin', 'departmental_director',
  'zone_leader', 'district_pastor', 'associate_pastor', 'church_treasurer', 'delegated_user',
] as const;

export function staffPath(f: StaffFilters, page: number): string {
  const q = new URLSearchParams();
  if (f.search.trim()) q.set('search', f.search.trim());
  if (f.zoneId) q.set('zone', String(f.zoneId));
  if (f.districtId) q.set('district', String(f.districtId));
  if (f.role) q.set('role', f.role);
  if (page > 1) q.set('page', String(page));
  return q.size ? `staff?${q.toString()}` : 'staff';
}

/** Another zone drops the district; choosing a district keeps the zone it was chosen in. */
export const staffZone = (f: StaffFilters, zoneId: number | undefined): StaffFilters =>
  zoneId === f.zoneId ? f : { ...f, zoneId, districtId: undefined };

/** Where a posting is: the church, district and zone, or the unit, by name. */
export function postingPlace(p: StaffPosting): string | null {
  const named = [p.church?.name, p.district?.name, p.zone?.name, p.unit?.name].filter(Boolean);
  return named.length > 0 ? named.join(', ') : p.target;
}
