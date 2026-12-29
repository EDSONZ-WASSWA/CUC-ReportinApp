import type { Page } from '@playwright/test';

import { paperModel } from './p4-mocks';
import { API, mockP8 } from './p8-mocks';
import { USER } from './p2-mocks';

/**
 * Mocked API for the technical intervention screens (L245). Shapes follow API_CONTRACT.md "Phase 9",
 * Interventions; the rest of the app is answered by the phase 8 mocks. All names and figures are made up.
 */
export type Side = 'admin' | 'recipient';

const later = (minutes: number) => new Date(Date.now() + minutes * 60_000).toISOString();
const named = (id: number, name: string) => ({ id, name });

type State = 'pending' | 'approved' | 'refused' | 'revoked' | 'withdrawn' | 'expired';

function item(side: Side, id: number, status: State, extra: Record<string, unknown> = {}) {
  const live = status === 'approved';
  const decided = status !== 'pending' && status !== 'withdrawn';
  return {
    id, status,
    submission: {
      id: 810 + id, reference_no: `CUC/DM/2026/0004${id}`, form: "Monthly District Leader's Report", form_display_name: "District Leader Monthly Report",
      period: 'November 2026', period_id: 5, subject: { type: 'district', ...named(7, ['Makerere', 'Nsambya', 'Rubaga', 'Seeta'][id % 4]!) },
      district: named(7, ['Makerere', 'Nsambya', 'Rubaga', 'Seeta'][id % 4]!), zone: named(1, 'Central Kampala Zone'),
    },
    requester: named(1, 'Ivy Admin'), requester_kind: 'it_admin',
    reason: 'The pastor says the total in section B prints wrongly. I need to see the layout.',
    requested_at: later(-600),
    decided_at: decided ? later(-500) : null,
    decided_by: decided ? named(2, 'Pr. Paul President') : null,
    decision_note: status === 'refused' ? 'Ask the pastor to send you a photo instead.' : null,
    grant_hours: live || status === 'expired' ? 24 : null,
    expires_at: live ? later(23 * 60) : status === 'expired' ? later(-60) : null,
    views: live ? { count: 2, last_at: later(-30) } : { count: 0, last_at: null },
    can: {
      approve: side === 'recipient' && status === 'pending', refuse: side === 'recipient' && status === 'pending',
      revoke: side === 'recipient' && live, withdraw: side === 'admin' && status === 'pending', open: side === 'admin' && live,
    },
    ...extra,
  };
}

/** The paper as the server sends it, plus a giving table with the names hidden (D69). */
function paper() {
  const model = paperModel({ rows: 6 });
  const cell = (kind: string, text: string) => ({ kind, text });
  const names = {
    kind: 'table', section: 'b', repeat_header: true,
    columns: [{ key: 'name', label: 'Member', width: 3, align: 'left' }, { key: 'tithe', label: 'Tithe', width: 1, align: 'right' }],
    header_rows: [[{ text: 'Member', colspan: 1, rowspan: 1 }, { text: 'Tithe', colspan: 1, rowspan: 1 }]],
    rows: ['40,000', '25,000', '60,000'].map((amount) => ({ kind: 'data', cells: [cell('value', '•••'), cell('value', amount)] })),
    totals: null,
  };
  // The verification link is left in, to show that the app drops it.
  return { ...model, blocks: [...model.blocks.slice(0, 2), names, ...model.blocks.slice(2)], footer: { ...model.footer, edited: null }, warnings: [], read_only: true };
}

export async function mockInterventions(page: Page, side: Side, opts: { empty?: boolean } = {}) {
  const { requests } = await mockP8(page);
  const list = opts.empty ? [] : [
    item(side, 1, 'pending'), item(side, 2, 'approved'), item(side, 3, 'refused'), item(side, 4, 'expired'),
  ];
  const me = {
    ...USER,
    ...(side === 'admin'
      ? { permissions: ['users.manage', 'audit.view', 'backups.manage', 'interventions.request'], roles: ['it_admin'] }
      : { name: 'Pr. Paul President', roles: ['president'], permissions: ['reports.view.all', 'staff.view', 'interventions.decide'], views: ['conference'] }),
    postings: [], zone_leaderships: [],
  };
  const state = { revoked: false };

  await page.route(`${API}/**`, async (route) => {
    const req = route.request();
    const cors = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
    const url = new URL(req.url());
    const p = url.pathname.replace('/api/v1/', '');
    const mine = p === 'me' || p === 'forms' || p.startsWith('forms/') || p === 'admin/report-index' || p.startsWith('interventions');
    if (req.method() === 'OPTIONS' || !mine) return route.fallback();
    const body = req.postData() ? req.postDataJSON() : null;
    requests.push({ method: req.method(), path: p, search: url.search, body });
    const json = (data: unknown, status = 200) => route.fulfill({ status, headers: cors, contentType: 'application/json', body: JSON.stringify(data) });

    if (p === 'me') return json({ user: me });
    if (p === 'forms') return json({ data: [{ key: 'district_monthly', name: 'District Leader Monthly Report', cycle: 'monthly', subject_level: 'district', department: "President's Office" }] });
    if (p === 'forms/district_monthly') return json({ periods: [{ id: 5, label: 'November 2026', year: 2026, number: 11, starts_on: '2026-11-01', ends_on: '2026-11-30', due_on: '2026-12-05' }] });
    if (p === 'admin/report-index') {
      return json({ data: [812, 815].map((id, i) => ({ id, reference_no: `CUC/DM/2026/000${42 + i}`, form: { key: 'district_monthly', name: "Monthly District Leader's Report", display_name: 'District Leader Monthly Report' }, period: 'November 2026', subject: i ? 'Nsambya' : 'Makerere', status: 'submitted' })) });
    }
    if (p === 'interventions' && req.method() === 'POST') {
      list.unshift(item('admin', 9, 'pending', { reason: body.reason }));
      return json({ intervention: list[0] }, 201);
    }
    if (p === 'interventions') {
      const status = url.searchParams.get('status');
      const data = status ? list.filter((i) => i.status === status) : list;
      return json({ data, meta: { current_page: 1, last_page: 1, per_page: 25, total: data.length } });
    }
    const [, id, action] = p.split('/');
    const found = list.find((i) => i.id === Number(id));
    if (!found) return json({ error: { code: 'not_found', message: 'Not found.' } }, 404);
    if (!action) return json({ intervention: state.revoked ? { ...found, status: 'revoked' } : found });
    if (action === 'paper') return json({ paper: { ...paper(), expires_at: found.expires_at } });
    if (action === 'views') return json({ data: [{ at: later(-30), by: named(1, 'Ivy Admin'), format: 'paper' }, { at: later(-200), by: named(1, 'Ivy Admin'), format: 'report' }] });
    const next: Record<string, State> = { approve: 'approved', refuse: 'refused', revoke: 'revoked', withdraw: 'withdrawn' };
    list[list.indexOf(found)] = item(side, found.id, next[action]!, action === 'refuse' ? { decision_note: body.note } : {});
    return json({ intervention: list.find((i) => i.id === found.id) });
  });
  return { requests, revoke: () => { state.revoked = true; } };
}
