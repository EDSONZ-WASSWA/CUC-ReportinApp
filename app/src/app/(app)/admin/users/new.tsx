/** New account (L246.2, L246.3): the person's details, then D25's cascade; D31's warnings are confirmed before saving. */
import { router } from 'expo-router';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { useFormOptions, useWrite } from '../../../../features/accounts/api';
import { CascadePicker } from '../../../../features/accounts/CascadePicker';
import { EMPTY_PICK, pickBody, pickReady, warningsOf, type Choice } from '../../../../features/accounts/model';
import { TemporaryPasswordModal, useFailText, Warnings, type Issued } from '../../../../features/accounts/parts';
import { isValidPassword, passwordErrorText, passwordRuleText } from '../../../../lib/passwordRule';
import { errorField } from '../../../../features/structure/model';
import { GlassCard } from '../../../../ui/GlassCard';
import { InlineMessage } from '../../../../ui/InlineMessage';
import { NeuButton } from '../../../../ui/NeuButton';
import { NeuInput } from '../../../../ui/NeuInput';
import { PageHeader } from '../../../../ui/PageHeader';
import { Screen } from '../../../../ui/Screen';
import { LoadNotice } from '../../../../ui/states';

export default function NewUser() {
  const { t } = useTranslation();
  const options = useFormOptions();
  const write = useWrite<Issued & { user: { id: number }; warnings?: string[] }>();
  const failText = useFailText();
  const [details, setDetails] = useState({ name: '', email: '', phone: '', password: '' });
  const [pick, setPick] = useState<Choice>(EMPTY_PICK);
  const [error, setError] = useState<{ text: string; field: string | null } | null>(null);
  const [issued, setIssued] = useState<(Issued & { id: number }) | null>(null);
  // 409 posting_warnings (D31): nothing is saved until confirmed.
  const [warnings, setWarnings] = useState<string[] | null>(null);
  const option = options.data?.find((o) => o.role === pick.role);
  const set = (patch: Partial<typeof details>) => { setDetails((d) => ({ ...d, ...patch })); setWarnings(null); };
  const ready = details.name.trim() && details.email.trim() && (details.password === '' || isValidPassword(details.password)) && pickReady(option, pick);

  const create = () => {
    setError(null);
    write
      .mutateAsync({
        path: 'admin/users',
        body: {
          name: details.name.trim(), email: details.email.trim(), phone: details.phone.trim() || null,
          password: details.password || undefined, ...pickBody(option!, pick),
          ...(warnings ? { acknowledge_warnings: true } : {}),
        },
      })
      .then((r) => setIssued({ id: r.user.id, name: details.name, temporary_password: r.temporary_password, temporary_password_expires_at: r.temporary_password_expires_at, warnings: r.warnings }))
      .catch((e) => {
        const codes = warningsOf(e);
        setWarnings(codes);
        if (!codes) setError({ text: failText(e), field: errorField(e) });
      });
  };

  return (
    <Screen>
      <PageHeader title={t('admin.create_account')} description={t('accounts.new_hint')} />
      <LoadNotice of={options} />
      <GlassCard>
        <NeuInput label={t('common.full_name')} value={details.name} onChangeText={(name) => set({ name })} />
        <NeuInput label={t('common.email')} value={details.email} onChangeText={(email) => set({ email })} autoCapitalize="none" autoCorrect={false} keyboardType="email-address" />
        <NeuInput label={t('common.phone')} value={details.phone} onChangeText={(phone) => set({ phone })} keyboardType="phone-pad" />
        <NeuInput label={t('admin.password_hint')} value={details.password} onChangeText={(password) => set({ password })} autoCapitalize="none" autoCorrect={false} error={passwordErrorText(details.password, t)} hint={passwordRuleText(t)} />
        <CascadePicker
          options={options.data ?? []}
          value={pick}
          onChange={(next) => { setPick(next); setError(null); setWarnings(null); }}
          errorAt={error?.field ? { field: error.field, message: error.text } : null}
        />
        {warnings ? <Warnings codes={warnings} /> : null}
        {error ? <InlineMessage kind="error">{error.text}</InlineMessage> : null}
        <NeuButton title={warnings ? t('admin.posting_confirm_anyway') : t('common.create')} loading={write.isPending} disabled={!ready} onPress={create} />
      </GlassCard>
      <TemporaryPasswordModal issued={issued} onClose={() => { const id = issued?.id; setIssued(null); router.replace(`/(app)/admin/users/${id}` as never); }} />
    </Screen>
  );
}
