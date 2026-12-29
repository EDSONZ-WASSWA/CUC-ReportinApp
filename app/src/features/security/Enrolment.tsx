import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';
import { SvgXml } from 'react-native-svg';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { copyText } from '../../lib/copy';
import { anyCodeReady, cleanAnyCode, cleanCode, codeReady, groupSecret } from '../../lib/secondStep';
import { useTheme } from '../../lib/theme';
import { InlineMessage } from '../../ui/InlineMessage';
import { NeuButton } from '../../ui/NeuButton';
import { NeuInput } from '../../ui/NeuInput';
import { confirmTotp, startTotp, type TotpStart } from './api';
import { RecoveryCodes } from './RecoveryCodes';
import { useRefusalText } from './useRefusalText';
import { crispQr } from '../forms/paper/layout';

const QR_SIZE = 200;

/**
 * Setting up an authenticator app (L238): the password, then the QR code or the typed key and a first code, then
 * the recovery codes. The secret and the codes live in this component only. `replacing` asks for a current code
 * too. `onIssued` fires when the codes are shown: the second step is then on, and the caller keeps this mounted
 * until `onDone`.
 */
export function Enrolment({ replacing, onIssued, onDone }: { replacing?: boolean; onIssued?: () => void; onDone: () => Promise<void> }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const say = useRefusalText();
  const [password, setPassword] = useState('');
  const [oldCode, setOldCode] = useState('');
  const [start, setStart] = useState<TotpStart | null>(null);
  const [code, setCode] = useState('');
  const [codes, setCodes] = useState<string[] | null>(null);
  const [copied, setCopied] = useState<boolean | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const run = async (work: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try {
      await work();
    } catch (e) {
      // A secret that has expired or run out of tries starts over at the password.
      if ((e as { code?: string }).code === 'second_step_no_pending') {
        setStart(null);
        setCode('');
      }
      setError(say(e));
    } finally {
      setBusy(false);
    }
  };

  const ready = password !== '' && (!replacing || anyCodeReady(oldCode));
  const begin = () => {
    if (!ready || busy) return;
    void run(async () => {
      setStart(await startTotp(password, replacing ? oldCode : undefined));
      setPassword('');
      setOldCode('');
    });
  };
  const confirm = () => {
    if (!codeReady('totp', code) || busy) return;
    void run(async () => {
      const answer = await confirmTotp(code);
      onIssued?.();
      setCodes(answer.recovery_codes);
      setStart(null);
    });
  };
  const finish = () => void run(onDone);

  if (codes) {
    return (
      <View>
        <Text accessibilityRole="header" style={[styles.heading, { color: theme.text }]}>{t('second_step.codes_title')}</Text>
        <RecoveryCodes codes={codes} onDone={finish} busy={busy} />
        {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      </View>
    );
  }

  if (!start) {
    return (
      <View>
        <Text style={[styles.body, { color: theme.textSoft }]}>{t('second_step.password_first')}</Text>
        <NeuInput label={t('common.current_password')} secureTextEntry autoComplete="current-password" autoCapitalize="none" value={password} onChangeText={setPassword} onSubmitEditing={begin} />
        {replacing ? (
          <NeuInput label={t('second_step.code_or_recovery')} autoCapitalize="characters" autoCorrect={false} autoComplete="one-time-code" value={oldCode} onChangeText={(v) => setOldCode(cleanAnyCode(v))} onSubmitEditing={begin} />
        ) : null}
        {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
        <NeuButton title={t('second_step.start')} onPress={begin} loading={busy} disabled={!ready} fullWidth />
      </View>
    );
  }

  return (
    <View>
      {(['step_install', 'step_add', 'step_enter'] as const).map((key, i) => (
        <Text key={key} style={[styles.step, { color: theme.text }]}>{`${i + 1}. ${t(`second_step.${key}`)}`}</Text>
      ))}
      {/* A QR code needs a white ground in both themes. */}
      <View accessibilityRole="image" accessibilityLabel={t('second_step.qr_label')} style={styles.qr}>
        <SvgXml xml={crispQr(start.qr_svg)} width={QR_SIZE} height={QR_SIZE} />
      </View>
      <Text style={[styles.hint, { color: theme.textSoft }]}>{t('second_step.secret_label')}</Text>
      <Text selectable testID="totp-secret" style={[styles.secret, { color: theme.text, backgroundColor: theme.inputBg, borderColor: theme.border }]}>{groupSecret(start.secret)}</Text>
      <NeuButton title={t('second_step.copy_secret')} variant="secondary" onPress={() => void copyText(start.secret).then(setCopied)} />
      {copied === null ? null : <InlineMessage kind={copied ? 'ok' : 'error'}>{t(copied ? 'second_step.copied' : 'second_step.copy_failed')}</InlineMessage>}
      <View style={styles.gap} />
      <NeuInput label={t('second_step.code_label')} variant="number" autoComplete="one-time-code" textContentType="oneTimeCode" value={code} onChangeText={(v) => setCode(cleanCode('totp', v))} onSubmitEditing={confirm} />
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <NeuButton title={t('second_step.confirm')} onPress={confirm} loading={busy} disabled={!codeReady('totp', code)} fullWidth />
    </View>
  );
}

const styles = StyleSheet.create({
  heading: { fontFamily: Fonts.heading, fontSize: FontSize.base, marginBottom: 8 },
  body: { fontFamily: Fonts.body, fontSize: FontSize.sm, lineHeight: 20, marginBottom: 12 },
  step: { fontFamily: Fonts.body, fontSize: FontSize.sm, lineHeight: 20, marginBottom: 6 },
  qr: { alignSelf: 'center', backgroundColor: '#ffffff', padding: 12, borderRadius: Radius.control, marginVertical: 10 },
  hint: { fontFamily: Fonts.body, fontSize: FontSize.xs, marginBottom: 4 },
  secret: { fontFamily: Fonts.bodyBold, fontSize: FontSize.base, letterSpacing: 1, textAlign: 'center', borderWidth: 1, borderRadius: Radius.control, padding: 12, marginBottom: 4 },
  gap: { height: 8 },
});
