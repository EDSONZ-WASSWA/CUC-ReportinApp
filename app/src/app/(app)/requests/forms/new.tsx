import { useLocalSearchParams, useRouter } from 'expo-router';
import { useMemo, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../../../../constants/theme';
import { ApiError } from '../../../../lib/api';
import { usePublishedForms } from '../../../../features/reports/api';
import { useCreateRequest, type RequestKind } from '../../../../features/requests/api';
import { myUnits } from '../../../../features/requests/model';
import { requestPreset } from '../../../../features/reports/departmentModel';
import { pickAndUploadScan } from '../../../../features/requests/scans';
import { useAuth } from '../../../../lib/auth';
import { useTheme } from '../../../../lib/theme';
import { GlassCard } from '../../../../ui/GlassCard';
import { InlineMessage } from '../../../../ui/InlineMessage';
import { NeuButton } from '../../../../ui/NeuButton';
import { NeuInput } from '../../../../ui/NeuInput';
import { NeuSelect } from '../../../../ui/NeuSelect';
import { PageHeader } from '../../../../ui/PageHeader';
import { Screen } from '../../../../ui/Screen';
import { EmptyState } from '../../../../ui/states';
import { withReference } from '../../../../lib/requestRef';

const KINDS: RequestKind[] = ['new', 'change', 'retire', 'settings'];

/** Ask the IT admin for a new form, a change, a retirement or a ticks change, with the paper form attached (D4, L155). */
export default function NewFormRequest() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { user, can } = useAuth();
  const router = useRouter();
  const create = useCreateRequest();
  const forms = usePublishedForms({ includeRetired: true });
  const units = useMemo(() => myUnits(user), [user]);

  // L199: My Reports opens this screen preset to "change" with the chosen form, else "new".
  const params = useLocalSearchParams<{ kind?: string; form?: string }>();
  const [preset] = useState(() => requestPreset(params));
  const [kind, setKind] = useState<RequestKind>(preset.kind);
  const [unitKey, setUnitKey] = useState<string | null>(null);
  const [chosenForm, setFormKey] = useState<string | null>(preset.formKey);
  const [title, setTitle] = useState('');
  const [details, setDetails] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [scans, setScans] = useState<string[]>([]);
  const [createdId, setCreatedId] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);

  if (!can('forms.request')) return <Screen><EmptyState title={t('admin.no_access')} hint={t('builder.req.no_access_hint')} /></Screen>;
  if (units.length === 0) return <Screen><EmptyState title={t('builder.req.no_unit')} hint={t('builder.req.no_unit_hint')} /></Screen>;

  // A preset form chooses its owner unit when the caller holds it.
  const presetUnit = (forms.data ?? []).find((f) => f.key === preset.formKey)?.department_key ?? null;
  const unit = units.find((u) => u.key === (unitKey ?? (units.length === 1 ? units[0].key : presetUnit))) ?? null;
  // L155: only the owner unit asks about an existing form. The list shows this unit's forms.
  // The owner may ask to change or retire a retired form too: that is how it comes back (B6). The unit is matched by key when the API sends it.
  const ownForms = (forms.data ?? []).filter((f) => (
    f.owned && unit !== null
    && (f.department_key != null ? f.department_key === unit.key : f.department === unit.name)
    && (f.status !== 'retired' || kind === 'change' || kind === 'retire')
  ));
  // A preset form the unit does not own stays unchosen.
  const formKey = ownForms.some((f) => f.key === chosenForm) ? chosenForm : null;
  const needsForm = kind !== 'new';
  const ready = unit !== null && title.trim() !== '' && details.trim() !== '' && (!needsForm || formKey !== null);

  const fail = (e: unknown) => setError(e instanceof ApiError ? withReference(t(`builder.err.${e.code}`, { defaultValue: e.message }), e) : t('builder.actions.failed'));

  /** The request first, then the scans (the server needs the request's id). A failed scan leaves the request made. */
  const submit = async () => {
    if (!unit) return;
    setError(null);
    setBusy(true);
    try {
      const id = createdId ?? (await create.mutateAsync({ kind, unit_key: unit.key, ...(needsForm ? { form_key: formKey! } : {}), title: title.trim(), details: details.trim() })).request.id;
      setCreatedId(id);
      router.replace('/(app)/requests/forms' as never);
    } catch (e) {
      fail(e);
    } finally {
      setBusy(false);
    }
  };

  /** Scans are attached once the request exists: the first press makes the request, then the picker opens. */
  const addScan = async () => {
    if (!unit) return;
    setError(null);
    setBusy(true);
    try {
      let id = createdId;
      if (id === null) {
        id = (await create.mutateAsync({ kind, unit_key: unit.key, ...(needsForm ? { form_key: formKey! } : {}), title: title.trim(), details: details.trim() })).request.id;
        setCreatedId(id);
      }
      const file = await pickAndUploadScan(id);
      setScans((s) => [...s, file.name]);
    } catch (e) {
      if (!(e instanceof ApiError && e.code === 'cancelled')) fail(e);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Screen>
      <PageHeader title={t('builder.req.new')} description={t('builder.req.new_description')} />
      <GlassCard>
        <NeuSelect
          label={t('builder.req.kind_label')}
          value={kind}
          options={KINDS.map((k) => ({ value: k, label: t(`builder.req.kind.${k}`) }))}
          disabled={createdId !== null}
          onChange={(v) => { setKind(v as RequestKind); setFormKey(null); }}
        />
        <Text style={[styles.hint, { color: theme.textSoft }]}>{t(`builder.req.kind_hint.${kind}`)}</Text>
        {units.length > 1 ? (
          <NeuSelect label={t('builder.req.unit')} value={unit?.key ?? null} options={units.map((u) => ({ value: u.key, label: u.name }))} placeholder={t('builder.req.pick_unit')} disabled={createdId !== null} onChange={(v) => { setUnitKey(v); setFormKey(null); }} />
        ) : (
          <Text style={[styles.unit, { color: theme.text }]}>{unit?.name}</Text>
        )}
        {needsForm ? (
          <NeuSelect
            label={t('builder.req.form')}
            value={formKey}
            options={ownForms.map((f) => ({ value: f.key, label: f.status === 'retired' ? `${f.name} (${t('builder.req.retired_form')})` : f.name }))}
            placeholder={ownForms.length === 0 ? t('builder.req.no_forms') : t('builder.req.pick_form')}
            disabled={createdId !== null}
            onChange={setFormKey}
          />
        ) : null}
        <NeuInput label={t('builder.req.title_label')} value={title} onChangeText={setTitle} editable={createdId === null} maxLength={200} />
        <NeuInput label={t('builder.req.details_label')} variant="multiline" value={details} onChangeText={setDetails} editable={createdId === null} maxLength={5000} />

        <Text style={[styles.sub, { color: theme.text }]}>{t('builder.req.scans_title')}</Text>
        <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.req.scans_hint')}</Text>
        {scans.map((n, i) => <Text key={i} style={[styles.hint, { color: theme.good }]}>{n}</Text>)}
        <View style={styles.buttons}>
          <NeuButton title={t('builder.req.add_scan')} variant="secondary" onPress={() => void addScan()} disabled={!ready || busy} loading={busy} />
        </View>
        {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
        <View style={styles.buttons}>
          <NeuButton title={createdId !== null ? t('builder.req.done') : t('builder.req.send')} onPress={() => void submit()} disabled={!ready || busy} />
          <NeuButton title={t('common.cancel')} variant="secondary" onPress={() => router.back()} />
        </View>
      </GlassCard>
    </Screen>
  );
}

const styles = StyleSheet.create({
  hint: { fontSize: FontSize.sm, marginVertical: 6 },
  unit: { fontSize: FontSize.base, fontWeight: '700', marginVertical: 6 },
  sub: { fontSize: FontSize.base, fontWeight: '800', marginTop: 12 },
  buttons: { flexDirection: 'row', gap: 8, marginTop: 10, flexWrap: 'wrap' },
});
