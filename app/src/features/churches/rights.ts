/**
 * What a user may do to the church register, pure, the server's rule (ChurchController): the IT admin
 * (`structure.manage`) and a district's own pastors maintain it; officers rename a church or change its
 * type anywhere (`structure.rename` with `reports.view.all`) and nothing else (L226, D19).
 */
export type ChurchRightsUser = {
  can: (permission: string) => boolean;
  postings: readonly { position: string; district: { id: number } }[] | undefined;
};

const PASTORATE = ['district_pastor', 'associate_pastor'];

/** The districts the user pastors. */
export function pastorateDistrictIds(user: ChurchRightsUser): number[] {
  return (user.postings ?? []).filter((p) => PASTORATE.includes(p.position)).map((p) => p.district.id);
}

const maintains = (user: ChurchRightsUser, districtId: number | undefined) =>
  user.can('structure.manage')
  || (user.can('structure.rename') && districtId !== undefined && pastorateDistrictIds(user).includes(districtId));

/** `full` edits everything; `name_type` sends only the name and the type; `none` opens no editor. */
export type ChurchEdit = 'full' | 'name_type' | 'none';

export function churchEdit(user: ChurchRightsUser, districtId: number): ChurchEdit {
  if (maintains(user, districtId)) return 'full';
  return user.can('structure.rename') && user.can('reports.view.all') ? 'name_type' : 'none';
}

/**
 * The district "Add church" writes to, or undefined when the user may not add one. `picked` is the district
 * chosen on the screen, for those who pick; others add to the district they pastor.
 */
export function addDistrictId(user: ChurchRightsUser, picks: boolean, picked: number | undefined): number | undefined {
  const target = picks ? picked : pastorateDistrictIds(user)[0];
  return maintains(user, target) ? target : undefined;
}

/** The body of a church edit: with `name_type`, the server reads any other key as more than a rename. */
export function churchEditBody(
  edit: ChurchEdit,
  form: { name: string; type: string; active: boolean; districtId?: number },
): { name: string; type: string; active?: boolean; district_id?: number } {
  const { name, type, active, districtId } = form;
  return edit === 'full' ? { name, type, active, ...(districtId ? { district_id: districtId } : {}) } : { name, type };
}
