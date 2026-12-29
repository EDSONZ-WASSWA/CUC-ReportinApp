import { describe, expect, it } from 'vitest';

import { auditDetail } from '../src/features/admin/auditMeta';
import { actionKey, auditQuery, NO_FILTERS, plainAction, rangeOk } from '../src/features/audit/model';
import { restoreBody, restoreReady } from '../src/features/backups/model';
import { draftOf as policyDraft, valueOf } from '../src/features/reporting/model';
import { eventQuery, NO_EVENT_FILTERS, warningLine } from '../src/features/security/model';
import { byteSize, integrations } from '../src/features/status/model';
import { draftOf, draftReady, issueBody, needsResolution } from '../src/features/support/model';
import en from '../src/i18n/en.json';
import { mayOpen } from '../src/lib/adminAccess';

describe('audit redaction (L243.3)', () => {
  it('shows a hidden note in words instead of an empty value', () => {
    const d = auditDetail({ note: null, reason: null, version: 2 }, ['note', 'reason'], '(note hidden)');
    expect(d.facts).toEqual([
      { label: 'note', value: '(note hidden)' },
      { label: 'reason', value: '(note hidden)' },
      { label: 'version', value: '2' },
    ]);
  });
  it('names a redacted key even when meta does not carry it', () => {
    expect(auditDetail(null, ['note'], '(note hidden)').facts).toEqual([{ label: 'note', value: '(note hidden)' }]);
  });
  it('leaves a readable note as it is', () => {
    expect(auditDetail({ note: 'Check row 3' }, [], '(note hidden)').facts).toEqual([{ label: 'note', value: 'Check row 3' }]);
  });
});

describe('audit filters and names', () => {
  it('sends only what was chosen, and both dates', () => {
    expect(auditQuery(NO_FILTERS)).toBe('');
    const q = auditQuery({ ...NO_FILTERS, person: { id: 7, name: 'A' }, category: 'roles', from: '2026-12-01', to: '2026-12-01' }, 2);
    expect(q).toBe('user_id=7&category=roles&from=2026-12-01&to=2026-12-01&page=2');
  });
  it('drops an end date before the start', () => {
    expect(rangeOk('2026-12-02', '2026-12-01')).toBe(false);
    expect(auditQuery({ ...NO_FILTERS, from: '2026-12-02', to: '2026-12-01' })).toBe('from=2026-12-02');
  });
  it('has a plain name for each action, and words for one it does not know', () => {
    const names = en.audit.actions as Record<string, string>;
    for (const action of ['auth.login_failed', 'role.grant', 'submission.export', 'support.update']) {
      expect(names[actionKey(action).replace('audit.actions.', '')]).toBeTruthy();
    }
    expect(plainAction('church.moved_now')).toBe('Church moved now');
  });
});

describe('security warnings (L251.2)', () => {
  const format = { dateTime: (v: string) => `T(${v})`, day: (v: string) => `D(${v})`, someone: 'system' };
  it('words 20 or more failures from one address', () => {
    const line = warningLine({ kind: 'address_failures', ip: '10.0.0.9', count: 24, from: 'a', to: 'b' }, format);
    expect(line).toEqual({ key: 'security.warning.address_failures', params: { ip: '10.0.0.9', count: 24, from: 'T(a)', to: 'T(b)' }, userId: null });
  });
  it('words many new devices on one account and keeps the account to open', () => {
    const line = warningLine({ kind: 'new_devices', user: { id: 3, name: 'Sarah' }, count: 5, day: '2026-12-28' }, format);
    expect(line).toEqual({ key: 'security.warning.new_devices', params: { name: 'Sarah', count: 5, day: 'D(2026-12-28)' }, userId: 3 });
  });
  it('asks for events by type and dates', () => {
    expect(eventQuery({ ...NO_EVENT_FILTERS, type: 'lockout', from: '2026-12-01' }, 1)).toBe('type=lockout&from=2026-12-01&page=1');
  });
});

describe('support log (L253)', () => {
  it('asks for a resolution before resolving', () => {
    const d = { ...draftOf(null), title: 'Cannot sign in', status: 'resolved' as const };
    expect(needsResolution(d)).toBe(true);
    expect(draftReady(d)).toBe(false);
    expect(draftReady({ ...d, resolution: 'Reset the second step' })).toBe(true);
  });
  it('posts only what was filled in, and puts cleared fields as null', () => {
    const d = { ...draftOf(null, 'security'), title: ' Cannot sign in ' };
    expect(issueBody(d, false)).toEqual({ title: 'Cannot sign in', category: 'security' });
    expect(issueBody(d, true)).toMatchObject({ status: 'open', account_id: null, resolution: null });
  });
  it('sends one reporter, the account before the name', () => {
    const d = { ...draftOf(null), title: 'abc', reporter: { id: 4, name: 'A' }, reporterName: 'B' };
    expect(issueBody(d, true)).toMatchObject({ reporter_user_id: 4, reporter_name: null });
  });
});

describe('status, restore tests and the monthly forms', () => {
  it('says which integrations are set up, SMS as future work', () => {
    const list = integrations({ mail: { configured: true, mailer: 'smtp' }, push: { native: true, web: false } });
    expect(list.find((i) => i.key === 'mail')).toEqual({ key: 'mail', state: 'ok', detail: 'smtp' });
    expect(list.find((i) => i.key === 'push_web')?.state).toBe('missing');
    expect(list.find((i) => i.key === 'sms')?.state).toBe('future');
    expect(byteSize(52428800)).toBe('50.0 MB');
    expect(byteSize(null)).toBe('—');
  });
  it('takes a restore test dated today or before', () => {
    const d = { tested_on: '2026-12-29', result: 'passed' as const, notes: '  ok  ' };
    expect(restoreReady(d, '2026-12-29')).toBe(true);
    expect(restoreReady({ ...d, tested_on: '2026-12-30' }, '2026-12-29')).toBe(false);
    expect(restoreBody(d).notes).toBe('ok');
  });
  it('sends the monthly forms as a list, which may be empty', () => {
    expect(valueOf('send_gate_monthly_forms', policyDraft('send_gate_monthly_forms', ['b', 'a']))).toEqual(['a', 'b']);
    expect(valueOf('send_gate_monthly_forms', policyDraft('send_gate_monthly_forms', []))).toEqual([]);
  });
});

describe('the new pages are guarded', () => {
  const can = (...held: string[]) => (p: string) => held.includes(p);
  it('opens each by its permission only', () => {
    expect(mayOpen('/admin/support/new', can('support.manage'))).toBe(true);
    expect(mayOpen('/admin/support', can('audit.view'))).toBe(false);
    expect(mayOpen('/admin/security', can('audit.view'))).toBe(true);
    expect(mayOpen('/admin/audit', can('settings.manage'))).toBe(false);
    expect(mayOpen('/admin/status', can('settings.manage'))).toBe(true);
  });
});
