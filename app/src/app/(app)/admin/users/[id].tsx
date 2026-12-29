/**
 * One person (L246): details, postings, the security panel and the actions on the account. What is offered
 * follows `can.manage`; a privileged account the caller may not manage keeps sign-out and unlock (L256.6).
 */
import { useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useFormOptions, useSecurity, useUser, useWrite, type Security, type UserDetail } from '../../../../features/accounts/api';
import { CascadePicker } from '../../../../features/accounts/CascadePicker';
import {
  ACCOUNT_TONE, actionsFor, pickReady, secondStepState, suspendLimits, suspendReady, textReady, type Choice, EMPTY_PICK, type AccountActions,
  warningsOf,
} from '../../../../features/accounts/model';
import { Buttons, ConfirmDialog, Heading, Line, TemporaryPasswordModal, useFailText, Warnings, type Ask, type Issued } from '../../../../features/accounts/parts';
import { useTerms } from '../../../../i18n/useTerms';
import { useAuth } from '../../../../lib/auth';
import { isValidPassword, passwordErrorText, passwordRuleText } from '../../../../lib/passwordRule';
import { useConfDate } from '../../../../lib/useConfDate';
import { DatePicker } from '../../../../ui/DatePicker';
import { GlassCard } from '../../../../ui/GlassCard';
import { InlineMessage } from '../../../../ui/InlineMessage';
import { Modal } from '../../../../ui/Modal';
import { NeuButton } from '../../../../ui/NeuButton';
import { NeuInput } from '../../../../ui/NeuInput';
import { PageHeader } from '../../../../ui/PageHeader';
import { Screen } from '../../../../ui/Screen';
import { StatusPill } from '../../../../ui/StatusBadge';
import { LoadNotice, SkeletonList } from '../../../../ui/states';

type Dialog = 'edit' | 'suspend' | 'posting' | 'reset_second' | 'password' | null;
type Run = (path: string, ok: string, body?: unknown, method?: 'POST' | 'PUT') => Promise<unknown>;

export default function UserScreen() {
  const id = Number(useLocalSearchParams<{ id: string }>().id);
  const user = useUser(Number.isFinite(id) ? id : null);
  const security = useSecurity(Number.isFinite(id) ? id : null);
  const { t } = useTranslation();
  if (!user.data) {
    return (
      <Screen>
        <PageHeader title={t('admin.user')} />
        <LoadNotice of={user} />
        {user.isLoading ? <SkeletonList rows={5} /> : null}
      </Screen>
    );
  }
  return <Person user={user.data} security={security.data} securityQuery={security} />;
}

function Person({ user, security, securityQuery }: { user: UserDetail; security: Security | undefined; securityQuery: ReturnType<typeof useSecurity> }) {
  const { user: me, can } = useAuth();
  const { t } = useTranslation();
  const terms = useTerms();
  const date = useConfDate();
  const write = useWrite<Record<string, unknown>>();
  const failText = useFailText();
  const [dialog, setDialog] = useState<Dialog>(null);
  const [ask, setAsk] = useState<Ask | null>(null);
  const [message, setMessage] = useState<{ ok: boolean; text: string } | null>(null);
  const [warnings, setWarnings] = useState<string[]>([]);
  const [issued, setIssued] = useState<Issued | null>(null);
  const locked = !!user.locked || !!security?.lockout.locked || !!security?.lockout.second_step_locked_until;
  const actions = actionsFor({ ...user, second_step: security?.second_step ?? user.second_step }, me?.id, security?.sessions.length ?? 0, locked);
  const base = `admin/users/${user.id}`;

  const run: Run = (path, ok, body, method) => {
    setMessage(null);
    setWarnings([]);
    return write.mutateAsync({ path: path ? `${base}/${path}` : base, body, method })
      .then((r) => {
        setMessage({ ok: true, text: ok });
        setWarnings((r.warnings as string[] | undefined) ?? []);
        setDialog(null);
        return r;
      })
      .catch((e) => {
        setMessage({ ok: false, text: failText(e) });
        throw e;
      });
  };
  /** For a button: the refusal is already shown. */
  const go = (...args: Parameters<Run>) => void run(...args).catch(() => {});

  return (
    <Screen>
      <PageHeader title={user.name} description={[user.email, user.phone].filter(Boolean).join(' · ')} />
      {actions.edit ? null : <InlineMessage kind="error">{t('accounts.read_only')}</InlineMessage>}
      {message && !dialog ? <InlineMessage kind={message.ok ? 'ok' : 'error'}>{message.text}</InlineMessage> : null}
      <Warnings codes={warnings} />

      <GlassCard style={styles.card}>
        <Heading>{t('accounts.details')}</Heading>
        <View style={styles.pills}>
          <StatusPill tone={ACCOUNT_TONE[user.status] ?? 'not_started'} label={t(`accounts.status.${user.status}`, user.status)} />
          {locked ? <StatusPill tone="returned" label={t('accounts.locked')} /> : null}
          {user.privileged ? <StatusPill tone="received" label={t('accounts.privileged')} /> : null}
        </View>
        <Line soft={false}>{t('admin.roles_line', { roles: user.roles.map((r) => terms.role(r)).join(', ') || '—' })}</Line>
        {user.departments?.length ? <Line>{t('admin.departments_line', { list: user.departments.map((d) => terms.department(d.key, d.name)).join(', ') })}</Line> : null}
        {user.status === 'suspended' && user.suspended_until ? <Line>{t('accounts.suspended_until', { date: date.day(user.suspended_until, true) })}</Line> : null}
        {user.suspension_reason ? <Line>{t('accounts.reason_line', { reason: user.suspension_reason })}</Line> : null}
        <Line>{user.last_login_at ? t('accounts.last_login', { date: date.dateTime(user.last_login_at) }) : t('accounts.never_signed_in')}</Line>
        <Line>{user.last_activity_at ? t('accounts.last_activity', { date: date.dateTime(user.last_activity_at) }) : t('accounts.never_active')}</Line>
        {user.password_temporary_until ? <Line>{t('admin.password_temporary_until', { date: date.dateTime(user.password_temporary_until) })}</Line> : null}
        <Actions actions={actions} user={user} setDialog={(d) => { setMessage(null); setDialog(d); }} setAsk={setAsk} go={go} />
      </GlassCard>

      <GlassCard style={styles.card}>
        <Heading>{t('admin.postings')}</Heading>
        {(user.postings ?? []).length === 0 ? <Line>{t('accounts.no_postings')}</Line> : null}
        {(user.postings ?? []).map((p) => (
          <View key={p.id} style={styles.item}>
            <Line soft={false}>
              {[t(`accounts.position.${p.position}`, p.position), p.church, p.district, p.zone].filter(Boolean).join(' · ')}
            </Line>
            <Line>
              {[t(`postings.status_${p.status}`, p.status), p.starts_on ? date.day(p.starts_on, true) : null, p.ends_on ? `→ ${date.day(p.ends_on, true)}` : null].filter(Boolean).join(' · ')}
            </Line>
          </View>
        ))}
        {actions.posting ? <Buttons><NeuButton title={t('admin.change_posting')} variant="secondary" onPress={() => { setMessage(null); setDialog('posting'); }} /></Buttons> : null}
      </GlassCard>

      <SecurityPanel user={user} security={security} query={securityQuery} actions={actions} locked={locked} setAsk={setAsk} go={go} onReset={() => { setMessage(null); setDialog('reset_second'); }} />

      <EditDialog visible={dialog === 'edit'} user={user} error={message && !message.ok ? message.text : null} onClose={() => setDialog(null)} onSave={(body) => go('', t('common.saved'), body, 'PUT')} />
      <SuspendDialog visible={dialog === 'suspend'} name={user.name} error={message && !message.ok ? message.text : null} onClose={() => setDialog(null)} onSave={(body) => go('suspend', t('accounts.suspended_done'), body)} />
      <ReasonDialog
        visible={dialog === 'reset_second'}
        title={t('accounts.reset_second_step')}
        body={t('accounts.reset_second_step_body', { name: user.name })}
        action={t('accounts.reset_second_step')}
        min={5}
        error={message && !message.ok ? message.text : null}
        onClose={() => setDialog(null)}
        onSave={(reason) => go('second-step/reset', t('accounts.second_step_reset_done'), { reason })}
      />
      <PostingDialog visible={dialog === 'posting'} user={user} onClose={() => setDialog(null)} onSaved={(codes) => { setDialog(null); setMessage({ ok: true, text: t('admin.posting_moved') }); setWarnings(codes); }} />
      <PasswordDialog
        visible={dialog === 'password'}
        error={message && !message.ok ? message.text : null}
        onClose={() => setDialog(null)}
        onSave={(password) => {
          void run('reset-password', t('accounts.password_reset_done'), password ? { password } : {})
            .then((r) => setIssued({ name: user.name, ...(r as Omit<Issued, 'name'>) }))
            .catch(() => {});
        }}
      />
      <ConfirmDialog ask={ask} onClose={() => setAsk(null)} />
      <TemporaryPasswordModal issued={issued} onClose={() => setIssued(null)} />
    </Screen>
  );
}

function Actions({ actions, user, setDialog, setAsk, go }: { actions: AccountActions; user: UserDetail; setDialog: (d: Dialog) => void; setAsk: (a: Ask) => void; go: (...a: Parameters<Run>) => void }) {
  const { t } = useTranslation();
  return (
    <Buttons>
      {actions.edit ? <NeuButton title={t('admin.edit_details')} variant="secondary" onPress={() => setDialog('edit')} /> : null}
      {actions.resetPassword ? <NeuButton title={t('admin.reset_password')} variant="secondary" onPress={() => setDialog('password')} /> : null}
      {actions.suspend ? <NeuButton title={t('accounts.suspend')} variant="secondary" onPress={() => setDialog('suspend')} /> : null}
      {actions.unsuspend ? <NeuButton title={t('accounts.unsuspend')} onPress={() => go('unsuspend', t('accounts.unsuspended_done'))} /> : null}
      {actions.deactivate ? (
        <NeuButton
          title={t('admin.deactivate')}
          variant="danger"
          onPress={() => setAsk({ title: t('admin.deactivate'), body: t('accounts.deactivate_body', { name: user.name }), action: t('admin.deactivate'), danger: true, run: () => go('deactivate', t('admin.deactivated_done')) })}
        />
      ) : null}
      {actions.reactivate ? <NeuButton title={t('admin.reactivate')} onPress={() => go('reactivate', t('admin.reactivated_done'))} /> : null}
    </Buttons>
  );
}

function SecurityPanel({ user, security, query, actions, locked, setAsk, go, onReset }: {
  user: UserDetail;
  security: Security | undefined;
  query: ReturnType<typeof useSecurity>;
  actions: AccountActions;
  locked: boolean;
  setAsk: (a: Ask) => void;
  go: (...a: Parameters<Run>) => void;
  onReset: () => void;
}) {
  const { t } = useTranslation();
  const date = useConfDate();
  const second = secondStepState(security?.second_step);
  return (
    <GlassCard style={styles.card}>
      <Heading>{t('accounts.security')}</Heading>
      <LoadNotice of={query} />
      {!security ? (query.isLoading ? <SkeletonList rows={3} /> : null) : (
        <>
          <Line soft={false}>{t(`accounts.second_step_state.${second ?? 'off'}`)}</Line>
          {security.second_step.enabled ? <Line>{t('accounts.recovery_left', { count: security.second_step.recovery_codes_left })}</Line> : null}
          {security.second_step.email_fallback_blocked_until ? <Line>{t('accounts.email_blocked', { date: date.dateTime(security.second_step.email_fallback_blocked_until) })}</Line> : null}
          {security.lockout.locked && security.lockout.until ? <Line soft={false}>{t('accounts.locked_until', { date: date.dateTime(security.lockout.until) })}</Line> : null}
          {security.lockout.second_step_locked_until ? <Line soft={false}>{t('accounts.second_locked_until', { date: date.dateTime(security.lockout.second_step_locked_until) })}</Line> : null}
          {!locked ? <Line>{t('accounts.not_locked')}</Line> : null}
          <Buttons>
            {actions.unlock ? <NeuButton title={t('accounts.unlock')} onPress={() => go('unlock', t('accounts.unlocked_done'))} /> : null}
            {actions.resetSecondStep ? <NeuButton title={t('accounts.reset_second_step')} variant="secondary" onPress={onReset} /> : null}
          </Buttons>

          <View style={styles.block}>
            <Heading>{t('accounts.devices')}</Heading>
            {security.sessions.length === 0 ? <Line>{t('accounts.no_devices')}</Line> : null}
            {security.sessions.map((s) => (
              <View key={s.id} style={styles.item}>
                <Line soft={false}>{s.label ?? t(`accounts.client.${s.client}`, s.client)}</Line>
                <Line>{[s.ip_hint, s.last_used_at ? t('accounts.last_used', { date: date.dateTime(s.last_used_at) }) : null].filter(Boolean).join(' · ')}</Line>
              </View>
            ))}
            {actions.signOut ? (
              <Buttons>
                <NeuButton
                  title={t('accounts.sign_out_all')}
                  variant="secondary"
                  onPress={() => setAsk({ title: t('accounts.sign_out_all'), body: t('accounts.sign_out_body', { name: user.name }), action: t('accounts.sign_out_all'), run: () => go('sign-out', t('accounts.signed_out_done')) })}
                />
              </Buttons>
            ) : null}
          </View>

          <View style={styles.block}>
            <Heading>{t('accounts.sign_ins')}</Heading>
            {security.recent_sign_ins.length === 0 ? <Line>{t('accounts.no_sign_ins')}</Line> : null}
            {security.recent_sign_ins.map((e, i) => (
              <Line key={`${e.at}-${i}`} soft={e.result === 'success'}>
                {[date.dateTime(e.at), t(`accounts.result.${e.result}`, e.result), e.label, e.ip_hint, e.new_device ? t('accounts.new_device') : null].filter(Boolean).join(' · ')}
              </Line>
            ))}
          </View>
        </>
      )}
    </GlassCard>
  );
}

type DialogProps = { visible: boolean; error: string | null; onClose: () => void };

function EditDialog({ visible, user, error, onClose, onSave }: DialogProps & { user: UserDetail; onSave: (body: unknown) => void }) {
  const { t } = useTranslation();
  return (
    <Modal visible={visible} title={t('admin.edit_details')} onClose={onClose}>
      {visible ? <EditFields user={user} error={error} onSave={onSave} /> : null}
    </Modal>
  );
}

function EditFields({ user, error, onSave }: { user: UserDetail; error: string | null; onSave: (body: unknown) => void }) {
  const { t } = useTranslation();
  const [name, setName] = useState(user.name);
  const [email, setEmail] = useState(user.email ?? '');
  const [phone, setPhone] = useState(user.phone ?? '');
  return (
    <>
      <NeuInput label={t('common.full_name')} value={name} onChangeText={setName} />
      <NeuInput label={t('common.email')} value={email} onChangeText={setEmail} autoCapitalize="none" autoCorrect={false} keyboardType="email-address" />
      <NeuInput label={t('common.phone')} value={phone} onChangeText={setPhone} keyboardType="phone-pad" />
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <NeuButton title={t('admin.save_details')} disabled={!name.trim() || !email.trim()} onPress={() => onSave({ name: name.trim(), email: email.trim(), phone: phone.trim() || null })} />
    </>
  );
}

function SuspendDialog({ visible, name, error, onClose, onSave }: DialogProps & { name: string; onSave: (body: unknown) => void }) {
  const { t } = useTranslation();
  const today = useConfDate().today();
  const [until, setUntil] = useState('');
  const [reason, setReason] = useState('');
  return (
    <Modal visible={visible} title={t('accounts.suspend')} onClose={onClose}>
      <Line soft={false}>{t('accounts.suspend_body', { name })}</Line>
      <InlineMessage kind="error">{t('accounts.suspend_warning')}</InlineMessage>
      <DatePicker label={t('accounts.until')} value={until} onChange={setUntil} {...suspendLimits(today)} helper={t('accounts.until_hint')} />
      <NeuInput label={t('accounts.reason')} variant="multiline" value={reason} onChangeText={setReason} maxLength={500} />
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <NeuButton title={t('accounts.suspend')} variant="danger" disabled={!suspendReady(until, reason, today)} onPress={() => onSave({ until, reason: reason.trim() })} />
    </Modal>
  );
}

function ReasonDialog({ visible, title, body, action, min, error, onClose, onSave }: DialogProps & { title: string; body: string; action: string; min: number; onSave: (reason: string) => void }) {
  const { t } = useTranslation();
  const [reason, setReason] = useState('');
  return (
    <Modal visible={visible} title={title} onClose={onClose}>
      <Line soft={false}>{body}</Line>
      <NeuInput label={t('accounts.reason')} variant="multiline" value={reason} onChangeText={setReason} maxLength={500} />
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <NeuButton title={action} variant="danger" disabled={!textReady(reason, min)} onPress={() => onSave(reason.trim())} />
    </Modal>
  );
}

function PasswordDialog({ visible, error, onClose, onSave }: DialogProps & { onSave: (password: string) => void }) {
  const { t } = useTranslation();
  const [password, setPassword] = useState('');
  return (
    <Modal visible={visible} title={t('admin.reset_password')} onClose={onClose}>
      <NeuInput label={t('admin.reset_password_optional')} value={password} onChangeText={setPassword} autoCapitalize="none" autoCorrect={false} error={passwordErrorText(password, t)} hint={passwordRuleText(t)} />
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <NeuButton title={t('admin.reset_password')} disabled={password !== '' && !isValidPassword(password)} onPress={() => { onSave(password); setPassword(''); }} />
    </Modal>
  );
}

/** Move a pastor or an associate (`POST admin/users/{id}/posting`), with the cascade and D31's warning first. */
function PostingDialog({ visible, user, onClose, onSaved }: { visible: boolean; user: UserDetail; onClose: () => void; onSaved: (warnings: string[]) => void }) {
  const { t } = useTranslation();
  const write = useWrite<{ warnings?: string[] }>();
  const failText = useFailText();
  const [error, setError] = useState<string | null>(null);
  // 409 posting_warnings (D31): nothing moves until confirmed.
  const [warnings, setWarnings] = useState<string[] | null>(null);
  const clear = () => { setError(null); setWarnings(null); };
  const options = (useFormOptions().data ?? []).filter((o) => o.role === 'district_pastor' || o.role === 'associate_pastor');
  // The move takes a district, an optional church and no zone posting.
  const offered = options.map((o) => ({ ...o, can_create: true, optional: o.optional.filter((s) => s !== 'zone_leader') }));
  const [pick, setPick] = useState<Choice>(EMPTY_PICK);
  const [startsOn, setStartsOn] = useState('');
  const option = offered.find((o) => o.role === pick.role);
  const save = () => {
    setError(null);
    write
      .mutateAsync({
        path: `admin/users/${user.id}/posting`,
        body: { district_id: pick.district_id, position: pick.position, church_id: pick.church_id, ...(startsOn ? { starts_on: startsOn } : {}), ...(warnings ? { acknowledge_warnings: true } : {}) },
      })
      .then((r) => { clear(); onSaved(r.warnings ?? []); })
      .catch((e) => {
        const codes = warningsOf(e);
        setWarnings(codes);
        if (!codes) setError(failText(e));
      });
  };
  return (
    <Modal visible={visible} title={t('admin.change_posting')} onClose={() => { clear(); onClose(); }}>
      <CascadePicker options={offered} value={pick} onChange={(next) => { setPick(next); clear(); }} />
      <DatePicker label={t('accounts.starts_on_optional')} value={startsOn} onChange={(v) => { setStartsOn(v); clear(); }} clearable />
      {warnings ? <Warnings codes={warnings} /> : null}
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <NeuButton
        title={warnings ? t('admin.posting_confirm_anyway') : t('admin.move_posting')}
        loading={write.isPending}
        disabled={!pickReady(option, pick)}
        onPress={save}
      />
    </Modal>
  );
}

const styles = StyleSheet.create({
  card: { marginTop: 12 },
  pills: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: 4 },
  item: { marginTop: 8 },
  block: { marginTop: 20 },
});
