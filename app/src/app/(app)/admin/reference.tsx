/** Currencies (L248.4): add and edit, decimals included. Church targets are the officers' and come later (L249). */
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Buttons, Heading, Line } from '../../../features/accounts/parts';
import { useAdminMutation, useCurrencies, type AdminCurrency } from '../../../features/admin/api';
import { currencyBody, currencyErrorKey, currencyReady, EMPTY_CURRENCY, type CurrencyDraft } from '../../../features/admin/currency';
import { api } from '../../../lib/api';
import { GlassCard } from '../../../ui/GlassCard';
import { InlineMessage } from '../../../ui/InlineMessage';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuCheckbox } from '../../../ui/NeuCheckbox';
import { NeuInput } from '../../../ui/NeuInput';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { LoadNotice, SkeletonList } from '../../../ui/states';

export default function Currencies() {
  const { t } = useTranslation();
  const list = useCurrencies();
  const [editing, setEditing] = useState<AdminCurrency | 'new' | null>(null);
  const [saved, setSaved] = useState(false);
  return (
    <Screen>
      <PageHeader
        title={t('currencies.title')}
        description={t('currencies.hint')}
        actions={<NeuButton title={t('currencies.add')} onPress={() => { setSaved(false); setEditing('new'); }} />}
      />
      {saved ? <InlineMessage kind="ok">{t('common.saved')}</InlineMessage> : null}
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={3} /> : null}
      {(list.data ?? []).map((c) => (
        <GlassCard key={c.id} style={styles.card}>
          <Heading>{`${c.code} — ${c.name}`}</Heading>
          <Line>{[c.symbol, t('currencies.decimals_line', { count: c.decimals }), c.is_default ? t('admin.default_flag') : null, c.active ? null : t('common.inactive')].filter(Boolean).join(' · ')}</Line>
          <Buttons>
            <NeuButton title={t('common.edit')} variant="secondary" accessibilityLabel={`${t('common.edit')} ${c.code}`} onPress={() => { setSaved(false); setEditing(c); }} />
          </Buttons>
        </GlassCard>
      ))}
      <Modal visible={editing !== null} title={editing === 'new' ? t('currencies.add') : t('currencies.edit_title', { code: editing?.code ?? '' })} onClose={() => setEditing(null)}>
        {editing ? <CurrencyForm key={editing === 'new' ? 'new' : editing.id} currency={editing === 'new' ? null : editing} onDone={() => { setEditing(null); setSaved(true); }} /> : null}
      </Modal>
    </Screen>
  );
}

function CurrencyForm({ currency, onDone }: { currency: AdminCurrency | null; onDone: () => void }) {
  const { t } = useTranslation();
  const [draft, setDraft] = useState<CurrencyDraft>(currency ? { code: currency.code, name: currency.name, symbol: currency.symbol, decimals: String(currency.decimals), is_default: currency.is_default, active: currency.active } : EMPTY_CURRENCY);
  const [error, setError] = useState<string | null>(null);
  const save = useAdminMutation(
    (body: Record<string, unknown>) => api(currency ? `admin/currencies/${currency.id}` : 'admin/currencies', { method: currency ? 'PUT' : 'POST', body }),
    ['admin-currencies', 'config'],
  );
  const set = (patch: Partial<CurrencyDraft>) => { setDraft((d) => ({ ...d, ...patch })); setError(null); };
  const submit = () => {
    setError(null);
    save.mutateAsync(currencyBody(draft, !currency)).then(onDone).catch((e) => {
      const key = currencyErrorKey(e);
      setError(key ? t(key) : (e as Error).message);
    });
  };
  return (
    <View>
      {currency ? null : <NeuInput label={t('admin.currency_code')} value={draft.code} onChangeText={(code) => set({ code })} autoCapitalize="characters" maxLength={8} />}
      <NeuInput label={t('common.name')} value={draft.name} onChangeText={(name) => set({ name })} maxLength={100} />
      <NeuInput label={t('admin.currency_symbol')} value={draft.symbol} onChangeText={(symbol) => set({ symbol })} maxLength={16} />
      <NeuInput label={t('currencies.decimals')} value={draft.decimals} onChangeText={(decimals) => set({ decimals })} keyboardType="number-pad" hint={t('currencies.decimals_hint')} />
      <NeuCheckbox label={t('currencies.default')} value={draft.is_default} onChange={(is_default) => set({ is_default })} />
      {currency ? <NeuCheckbox label={t('currencies.active')} value={draft.active} onChange={(active) => set({ active })} /> : null}
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <Buttons>
        <NeuButton title={t('common.save')} loading={save.isPending} disabled={!currencyReady(draft)} onPress={submit} />
      </Buttons>
    </View>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12 },
});
