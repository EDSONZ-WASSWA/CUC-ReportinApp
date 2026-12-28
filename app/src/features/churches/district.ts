/** The district page of Churches (L226), pure: `GET /districts/{id}` and what the screen makes of it. */
import type { Church, TypeLists } from './api';

export type Pastor = {
  user_id: number; name: string; position: string; phone: string | null; email: string | null;
  /** An associate's church. */
  church: { id: number; name: string } | null;
  since: string | null;
};

export type DistrictPage = {
  district: { id: number; zone_id: number; zone: string | null; name: string; type: string | null; type_name: string | null; retired_on: string | null; church_count: number };
  zone: { id: number; code: string; name: string; type: string };
  heading_pastor: Omit<Pastor, 'position' | 'church'> | null;
  pastors: Pastor[];
  churches: Church[];
  meta: { types: TypeLists };
  can: { rename: boolean; rename_churches: boolean };
};

/** Everyone posted to the district besides the heading pastor: associates, and any second district pastor. */
export function otherPastors(page: Pick<DistrictPage, 'heading_pastor' | 'pastors'>): Pastor[] {
  return page.pastors.filter((p) => p.user_id !== page.heading_pastor?.user_id);
}

/** The body of a district rename: the name, and the type when one is chosen (never a cleared type). */
export function districtBody(name: string, type: string): { name: string; type?: string } {
  return { name: name.trim(), ...(type ? { type } : {}) };
}
