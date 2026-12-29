import { describe, expect, it } from 'vitest';

import { answerPath, permissionKey, rowState } from '../src/features/confirmations/model';
import { notificationHref } from '../src/features/notifications/href';

describe('an officer confirms a seat or a delegation (L265.2)', () => {
  it('answers on the route of its kind', () => {
    expect(answerPath({ kind: 'assistant_seat', id: 4 }, 'confirm')).toBe('assistant-seats/4/confirm');
    expect(answerPath({ kind: 'delegation', id: 9 }, 'decline')).toBe('delegations/9/decline');
    expect(permissionKey('reports.view.all')).toBe('reports_view_all');
  });

  it('shows the IT admin where a row stands', () => {
    expect(rowState({ confirmation: 'pending', live: false, revoked: false })).toBe('waiting');
    expect(rowState({ confirmation: 'declined', live: false })).toBe('declined');
    expect(rowState({ confirmation: 'lapsed', live: false })).toBe('lapsed');
    expect(rowState({ confirmation: 'confirmed', live: true })).toBe('live');
    expect(rowState({ confirmation: 'confirmed', live: false })).toBe('expired');
    expect(rowState({ confirmation: 'pending', revoked: true })).toBe('revoked');
    // A seat has no `live`.
    expect(rowState({ confirmation: 'confirmed' })).toBe('live');
  });

  it('opens the officer card, or the tab the request was prepared on', () => {
    expect(notificationHref({ type: 'assistant_seat_requested', data: { assistant_seat_id: 1 } })).toBe('/(app)/dashboard');
    expect(notificationHref({ type: 'delegation_requested', data: { delegation_id: 1 } })).toBe('/(app)/dashboard');
    expect(notificationHref({ type: 'confirmation_declined', data: { kind: 'delegation', id: 1 } })).toBe('/(app)/admin/teams?tab=delegations');
    expect(notificationHref({ type: 'confirmation_lapsed', data: { kind: 'assistant_seat', id: 1 } })).toBe('/(app)/admin/teams?tab=assistants');
    expect(notificationHref({ type: 'account_changed_by_admin', data: { change: 'assistant_seated' } })).toBe('/(app)/profile?tab=overview');
  });
});
