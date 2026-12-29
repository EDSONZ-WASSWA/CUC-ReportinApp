import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useAuth } from '../../lib/auth';
import { useConfig } from '../../lib/ConfigProvider';
import { formatDay } from '../../lib/format';
import { cleanAnyCode, anyCodeReady, cleanCode, codeReady } from '../../lib/secondStep';
import { useTheme } from '../../lib/theme';
import { InlineMessage } from '../../ui/InlineMessage';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { NeuInput } from '../../ui/NeuInput';
import { ErrorState, SkeletonBlock } from '../../ui/states';
import { newRecoveryCodes, turnOffSecondStep, useSecondStepState } from './api';
import { Enrolment } from './Enrolment';
import { RecoveryCodes } from './RecoveryCodes';
import { useRefusalText } from './useRefusalText';
import { withReference } from '../../lib/requestRef';

type Action = 'enrol' | 'replace' | 'codes' | 'off';

/** Profile › Security: the second sign-in step (L238). Each change asks for the current password. */
export function SecondStepPane() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { config } = useConfig();
  const { refresh } = useAuth();
  const state = useSecondStepState();
  const qc = useQueryClient();
  const [action, setAction] = useState<Action | null>(null);
  // Shown recovery codes cannot be asked for again, so the dialog stays until they are ticked as saved.
  const [locked, setLocked] = useState(false);
  const data = state.data;

  const close = () => { setLocked(false); setAction(null); };
  const done = async () => {
    close();
    // A change of the second step signs other devices out.
    void qc.invalidateQueries({ queryKey: ['me-sessions'] });
    await refresh();
    await state.refetch();
  };

  return (
    <View>
      <Text accessibilityRole="header" style={[styles.label, { color: theme.text }]}>{t('second_step.title')}</Text>
      {state.isPending ? <SkeletonBlock lines={2} /> : null}
      {state.isError && !data ? <ErrorState message={withReference(t('second_step.load_failed'), state.error)} onRetry={() => void state.refetch()} /> : null}
      {data ? (
        <>
          <Text style={[styles.hint, { color: theme.textSoft }]}>
            {data.enabled ? t('second_step.on', { date: formatDay(data.confirmed_at, config.signed_in?.calendar.timezone) }) : t('second_step.off')}
          </Text>
          {data.required ? <Text style={[styles.hint, { color: theme.textSoft }]}>{t('second_step.required_note')}</Text> : null}
          {data.enabled ? <Text style={[styles.hint, { color: theme.textSoft }]}>{t('second_step.codes_left', { count: data.recovery_codes_left })}</Text> : null}
          <View style={styles.row}>
            {data.enabled ? (
              <>
                <NeuButton title={t('second_step.regenerate')} variant="secondary" onPress={() => setAction('codes')} />
                <NeuButton title={t('second_step.replace')} variant="secondary" onPress={() => setAction('replace')} />
                {data.required ? null : <NeuButton title={t('second_step.turn_off')} variant="danger" onPress={() => setAction('off')} />}
              </>
            ) : (
              <NeuButton title={t('second_step.turn_on')} onPress={() => setAction('enrol')} />
            )}
          </View>
        </>
      ) : null}

      <Modal
        visible={action !== null}
        title={action ? t(`second_step.dialog_${action}`) : ''}
        onClose={() => { if (!locked) close(); }}
      >
        {action === 'enrol' || action === 'replace' ? <Enrolment replacing={action === 'replace'} onIssued={() => setLocked(true)} onDone={done} /> : null}
        {action === 'codes' || action === 'off' ? <Proof action={action} onIssued={() => setLocked(true)} onDone={done} /> : null}
        {locked ? null : <NeuButton title={t('common.cancel')} variant="ghost" onPress={close} />}
      </Modal>
    </View>
  );
}

/** The password and a code, for new recovery codes (a current TOTP) or for turning the second step off. */
function Proof({ action, onIssued, onDone }: { action: 'codes' | 'off'; onIssued: () => void; onDone: () => Promise<void> }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const say = useRefusalText();
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [codes, setCodes] = useState<string[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const totpOnly = action === 'codes';
  const ready = password !== '' && (totpOnly ? codeReady('totp', code) : anyCodeReady(code));

  const submit = async () => {
    if (!ready || busy) return;
    setBusy(true);
    setError(null);
    try {
      if (action === 'off') {
        await turnOffSecondStep(password, code);
        await onDone();
        return;
      }
      const answer = await newRecoveryCodes(password, code);
      onIssued();
      setCodes(answer.recovery_codes);
    } catch (e) {
      setError(say(e));
    } finally {
      setBusy(false);
    }
  };

  if (codes) return <RecoveryCodes codes={codes} onDone={() => void onDone()} />;
  return (
    <View>
      <Text style={[styles.hint, { color: theme.textSoft, marginBottom: 12 }]}>{t(action === 'off' ? 'second_step.off_body' : 'second_step.regenerate_body')}</Text>
      <NeuInput label={t('common.current_password')} secureTextEntry autoComplete="current-password" autoCapitalize="none" value={password} onChangeText={setPassword} />
      <NeuInput
        label={t(totpOnly ? 'second_step.code_label' : 'second_step.code_or_recovery')}
        variant={totpOnly ? 'number' : 'text'}
        autoCapitalize="characters"
        autoCorrect={false}
        autoComplete="one-time-code"
        value={code}
        onChangeText={(v) => setCode(totpOnly ? cleanCode('totp', v) : cleanAnyCode(v))}
        onSubmitEditing={() => void submit()}
      />
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <NeuButton title={t(action === 'off' ? 'second_step.turn_off' : 'second_step.regenerate')} variant={action === 'off' ? 'danger' : 'primary'} onPress={() => void submit()} loading={busy} disabled={!ready} fullWidth />
    </View>
  );
}

const styles = StyleSheet.create({
  label: { fontFamily: Fonts.bodySemi, fontSize: FontSize.base },
  hint: { fontFamily: Fonts.body, fontSize: FontSize.sm, lineHeight: 20, marginTop: 4 },
  row: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 8 },
});
