import { describe, expect, it } from 'vitest';

import { currencyBody, currencyErrorKey, currencyReady, EMPTY_CURRENCY } from '../src/features/admin/currency';
import { changeLines, departmentActions, inUseOf } from '../src/features/admin/departments';
import { controlFor, historyText, localizedOf, localizedValue } from '../src/features/settings/model';
import { notificationHref } from '../src/features/notifications/href';
import { helpLines, lengthOk, privacyText, requesterName } from '../src/features/privacy/model';
import { REGISTER_ROLES, registerPosition } from '../src/lib/registration';
import { approvalBody, approvalReady, draftOf, inForce, pendingRows, policyBody, valueOf, type Policies, type PolicyRow } from '../src/features/reporting/model';

const row = (patch: Partial<PolicyRow>): PolicyRow => ({ id: 1, scope: 'cycle', cycle: 'monthly', form: null, key: 'due_rule', value: { type: 'days_after_end', days: 5 }, effective_from: '2026-01-01', note: null, ...patch });
const defaults = { send_gate: { quarterly: 'after_period_end' }, due_rule: { type: 'days_after_end', days: 5 }, edit_window_hours: 48, reminders: { start_days_before: 7 }, 'reminders.weekly': { start_days_before: 2 } };

describe('reporting policy approval (L256.15)', () => {
  const ok = { by: 'CUC Executive Committee', reference: 'MIN 12/2026', on: '2026-12-01' };

  it('needs who, the reference and a date not in the future', () => {
    expect(approvalReady(ok, '2026-12-29')).toBe(true);
    expect(approvalReady({ ...ok, on: '2026-12-29' }, '2026-12-29')).toBe(true);
    for (const bad of [{ by: 'x' }, { by: '   ' }, { reference: ' ' }, { reference: 'r'.repeat(101) }, { on: '' }, { on: '2026-12-30' }]) {
      expect(approvalReady({ ...ok, ...bad }, '2026-12-29'), JSON.stringify(bad)).toBe(false);
    }
  });

  it('is sent trimmed', () => {
    expect(approvalBody({ by: ' Officer ', reference: ' L/4 ', on: '2026-12-01' })).toEqual({ by: 'Officer', reference: 'L/4', on: '2026-12-01' });
  });
});

describe('reporting policy values (D33-D35)', () => {
  const policies: Policies = {
    defaults,
    data: [
      row({ id: 1 }),
      row({ id: 2, value: { type: 'days_after_end', days: 10 }, effective_from: '2027-01-01' }),
      row({ id: 3, scope: 'form', cycle: null, form: 'youth_q', value: { type: 'days_after_end', days: 14 } }),
    ],
  };
  const monthly = { scope: 'cycle', cycle: 'monthly' } as const;

  it('reads the latest row that has started, the form before the cycle, then the default', () => {
    expect(inForce(policies, monthly, 'due_rule', '2026-12-29')).toMatchObject({ value: { days: 5 }, from: 'cycle' });
    expect(inForce(policies, monthly, 'due_rule', '2027-01-01')).toMatchObject({ value: { days: 10 } });
    expect(inForce(policies, { scope: 'form', form: 'youth_q', cycle: 'monthly' }, 'due_rule', '2026-12-29')).toMatchObject({ value: { days: 14 }, from: 'form' });
    expect(inForce(policies, { scope: 'form', form: 'other', cycle: 'monthly' }, 'due_rule', '2026-12-29').from).toBe('cycle');
    expect(inForce(policies, { scope: 'cycle', cycle: 'quarterly' }, 'send_gate', '2026-12-29')).toMatchObject({ value: 'after_period_end', from: 'default' });
    expect(inForce(policies, { scope: 'cycle', cycle: 'weekly' }, 'reminders', '2026-12-29').value).toEqual({ start_days_before: 2 });
  });

  it('lists saved changes that have not started', () => {
    expect(pendingRows(policies, monthly, 'due_rule', '2026-12-29').map((r) => r.id)).toEqual([2]);
  });

  it('makes a value only within the server’s limits', () => {
    expect(valueOf('due_rule', draftOf('due_rule', { days: 7 }))).toEqual({ type: 'days_after_end', days: 7 });
    expect(valueOf('due_rule', { ...draftOf('due_rule', null), days: '121' })).toBeNull();
    expect(valueOf('edit_window_hours', draftOf('edit_window_hours', 48))).toBe(48);
    const reminders = draftOf('reminders', { start_days_before: 2, every_days: 1, continue_days_after: 5, weekdays: ['sat', 'fri'] });
    expect(valueOf('reminders', reminders)).toEqual({ start_days_before: 2, every_days: 1, continue_days_after: 5, weekdays: ['fri', 'sat'], enabled: true });
    expect(valueOf('reminders', { ...reminders, every: '0' })).toBeNull();
    expect(valueOf('reminders', { ...reminders, weekdays: [], enabled: false })).toMatchObject({ weekdays: null, enabled: false });
  });

  it('names the cycle or the form', () => {
    expect(policyBody(monthly, 'edit_window_hours', 24)).toEqual({ scope: 'cycle', cycle: 'monthly', key: 'edit_window_hours', value: 24 });
    expect(policyBody({ scope: 'form', form: 'youth_q', cycle: 'quarterly' }, 'send_gate', 'any_time')).toEqual({ scope: 'form', form_key: 'youth_q', key: 'send_gate', value: 'any_time' });
  });
});

describe('departments (L248.2, L256.16)', () => {
  it('never retires an office, and only restores a retired one', () => {
    expect(departmentActions({ kind: 'office' })).not.toContain('retire');
    expect(departmentActions({ kind: 'department' })).toContain('retire');
    expect(departmentActions({ kind: 'department', retired_on: '2027-01-01' })).toEqual(['restore']);
  });

  it('reads what keeps a unit in use', () => {
    expect(inUseOf({ code: 'department_in_use', details: { members: 2, forms: ['youth_q'] } })).toEqual({ members: 2, forms: ['youth_q'] });
    expect(inUseOf({ code: 'item_retired' })).toBeNull();
  });

  it('words each changed field', () => {
    expect(changeLines({ before: { name: 'Youth' }, after: { name: 'Youth Ministries' } }, (f) => f)).toEqual(['name: Youth → Youth Ministries']);
    expect(changeLines({ before: null, after: { retired_on: '2027-01-01' } }, (f) => f)).toEqual(['retired_on: — → 2027-01-01']);
  });
});

describe('currencies (L248.4)', () => {
  const draft = { ...EMPTY_CURRENCY, code: 'ugx', name: 'Shilling', symbol: 'USh' };

  it('takes 0 to 4 decimals', () => {
    expect(currencyReady(draft)).toBe(true);
    for (const decimals of ['5', '-1', '1.5', '']) expect(currencyReady({ ...draft, decimals })).toBe(false);
  });

  it('sends the code only for a new currency', () => {
    expect(currencyBody(draft, true)).toEqual({ code: 'UGX', name: 'Shilling', symbol: 'USh', decimals: 0, is_default: false });
    expect(currencyBody({ ...draft, decimals: '2' }, false)).toEqual({ name: 'Shilling', symbol: 'USh', decimals: 2, is_default: false, active: true });
  });

  it('words the refusal to drop the only default', () => {
    expect(currencyErrorKey({ code: 'default_currency_required' })).toBe('currencies.default_required');
    expect(currencyErrorKey(new Error('x'))).toBeNull();
  });
});

describe('settings (L248.3, L254.1, L257.6)', () => {
  it('renders the phase 9 types', () => {
    expect(controlFor({ type: 'roles' })).toBe('roles');
    expect(controlFor({ type: 'localized_text' })).toBe('localized');
  });

  it('sends Luganda only when there is some, and never invents it', () => {
    expect(localizedOf({})).toEqual({ en: '', lg: '' });
    expect(localizedOf({ en: 'Notice' })).toEqual({ en: 'Notice', lg: '' });
    expect(localizedValue('Notice', '')).toEqual({ en: 'Notice' });
    expect(localizedValue('Notice', 'Ekirango')).toEqual({ en: 'Notice', lg: 'Ekirango' });
  });

  it('shows an old and a new value on one line', () => {
    expect(historyText(null)).toBe('—');
    expect(historyText([])).toBe('—');
    expect(historyText(['zone_leader', 'delegated_user'])).toBe('zone_leader, delegated_user');
    expect(historyText('x'.repeat(200))).toHaveLength(161);
  });
});

describe('privacy, help and account deletion (L254, L255)', () => {
  it('names a request whose account is gone', () => {
    const name = (row: Parameters<typeof requesterName>[0]) => requesterName(row, (id) => `Former user #${id}`, (id) => `User #${id}`);
    expect(name({ id: 7, account: { id: 52, name: 'Mary Nakato', roles: [] } })).toBe('Mary Nakato');
    expect(name({ id: 7, account: null, account_id: 52 })).toBe('Former user #52');
    expect(name({ id: 7, account: null })).toBe('User #7');
  });

  it('shows the notice in the language, else English, else nothing', () => {
    const privacy = { text: { en: 'Notice' }, updated_at: null };
    expect(privacyText(privacy, 'lg')).toBe('Notice');
    expect(privacyText({ text: { en: 'Notice', lg: 'Ekirango' }, updated_at: null }, 'lg')).toBe('Ekirango');
    expect(privacyText({ text: null, updated_at: null }, 'en')).toBeNull();
    expect(privacyText(undefined, 'en')).toBeNull();
    // The API's shape when no Luganda text is written (L263.4).
    expect(privacyText({ text: { en: 'Notice', lg: null }, updated_at: null }, 'lg')).toBe('Notice');
  });

  it('lists only the help details that are set', () => {
    expect(helpLines({ name: '', phone: '', email: '' })).toEqual([]);
    expect(helpLines({ phone: '+256 700 000 000', email: 'help@example.test' })).toEqual([
      { kind: 'phone', value: '+256 700 000 000', href: 'tel:+256700000000' },
      { kind: 'email', value: 'help@example.test', href: 'mailto:help@example.test' },
    ]);
  });

  it('counts a reason without its spaces', () => {
    expect(lengthOk('  ab  ', 3, 500)).toBe(false);
    expect(lengthOk('abc', 3, 500)).toBe(true);
  });

  it('opens the queue for the IT admin and Profile for the person', () => {
    expect(notificationHref({ type: 'account_deletion_requested', data: { deletion_request_id: 3 } })).toBe('/(app)/admin/deletion-requests');
    expect(notificationHref({ type: 'account_deletion_decided', data: { deletion_request_id: 3, decision: 'refused' } })).toBe('/(app)/profile?tab=security');
    expect(notificationHref({ type: '', data: { deletion_request_id: 3 } })).toBe('/(app)/admin/deletion-requests');
    expect(notificationHref({ type: 'backup_failed', data: { backup_id: 8 } })).toBe('/(app)/admin/backups');
  });
});

describe('self-registration over the shared cascade (L259.2)', () => {
  it('offers the three fixed roles, the treasurers as one role with two posts', () => {
    expect(REGISTER_ROLES.map((r) => r.role)).toEqual(['district_pastor', 'associate_pastor', 'church_treasurer']);
    expect(registerPosition({ role: 'district_pastor', position: '' })).toBe('district_pastor');
    expect(registerPosition({ role: 'church_treasurer', position: 'assistant_treasurer' })).toBe('assistant_treasurer');
    expect(registerPosition({ role: '', position: '' })).toBeNull();
  });
});
