import { Redirect, router } from 'expo-router';
import { useEffect, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../constants/theme';
import { useRefusalText } from '../features/security/useRefusalText';
import { useAuth } from '../lib/auth';
import { useConfig } from '../lib/ConfigProvider';
import { formatDateTime } from '../lib/format';
import { takeReturnTo } from '../lib/return-to';
import { cleanCode, codeReady, refusal, resendWait, type Method } from '../lib/secondStep';
import { homeFor } from '../lib/session';
import { useTheme } from '../lib/theme';
import { BrandLogo } from '../ui/BrandLogo';
import { GlassCard } from '../ui/GlassCard';
import { InlineMessage } from '../ui/InlineMessage';
import { LanguageToggle } from '../ui/LanguageToggle';
import { NeuButton } from '../ui/NeuButton';
import { NeuInput } from '../ui/NeuInput';
import { Screen } from '../ui/Screen';
import { ThemeToggle } from '../ui/ThemeToggle';

/** The second step of signing in (L238.3): a code, before any token exists. */
export default function SecondStepScreen() {
  const { user, challenge, verifySecondStep, emailSecondStepCode, cancelSecondStep } = useAuth();
  const { t, i18n } = useTranslation();
  const { appName } = useConfig();
  const { theme } = useTheme();
  const say = useRefusalText();
  const [method, setMethod] = useState<Method>('totp');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [left, setLeft] = useState<number | null>(null);
  const [locked, setLocked] = useState(false);
  const [emailed, setEmailed] = useState(false);
  const [emailOff, setEmailOff] = useState(false);
  const [wait, setWait] = useState(0);
  const [busy, setBusy] = useState(false);
  const [sending, setSending] = useState(false);

  useEffect(() => {
    if (wait <= 0) return undefined;
    const timer = setTimeout(() => setWait((w) => w - 1), 1000);
    return () => clearTimeout(timer);
  }, [wait]);

  // Nothing to answer (a reload, or back): the password comes first. While busy the submit routes itself.
  if (!challenge && !busy) return <Redirect href={(user ? homeFor(user) : '/login') as never} />;

  const back = () => {
    cancelSecondStep();
    router.replace('/login' as never);
  };
  const failed = (e: unknown, asked: Method) => {
    // The server cannot send this person a code; asking again would only be refused again.
    if (asked === 'email' && (e as { code?: string }).code === 'second_step_method_unavailable') setEmailOff(true);
    const r = refusal(e);
    if (r.restart) {
      cancelSecondStep();
      router.replace('/login?expired=1' as never);
      return;
    }
    if (r.attemptsLeft !== undefined) setLeft(r.attemptsLeft);
    setLocked(!!r.locked);
    setError(say(e));
  };

  const submit = async () => {
    if (busy || !codeReady(method, code)) return;
    setBusy(true);
    setError(null);
    try {
      const signed = await verifySecondStep(method, code);
      const home = homeFor(signed);
      // A visitor sent here from a verify link (D13) goes back to it, once the account may use the app.
      const returnTo = home === '/(app)/dashboard' ? takeReturnTo() : null;
      router.replace((returnTo ?? home) as never);
    } catch (e) {
      setCode('');
      failed(e, method);
      setBusy(false);
    }
  };

  const sendEmail = async () => {
    setSending(true);
    setError(null);
    try {
      setWait(resendWait(await emailSecondStepCode()));
      setMethod('email');
      setCode('');
      setEmailed(true);
    } catch (e) {
      failed(e, 'email');
    } finally {
      setSending(false);
    }
  };

  const use = (next: Method) => {
    setMethod(next);
    setCode('');
    setError(null);
    setLocked(false);
  };

  const attempts = left ?? challenge?.attempts_left ?? 0;
  const recovery = method === 'recovery';

  return (
    <Screen style={styles.center}>
      <View style={styles.toggles}>
        <LanguageToggle />
        <ThemeToggle />
      </View>
      <View style={styles.logoBar}>
        <BrandLogo size={56} />
        <Text style={[styles.brand, { color: theme.text }]}>{appName}</Text>
      </View>

      <GlassCard style={styles.card}>
        <Text accessibilityRole="header" style={[styles.heading, { color: theme.text }]}>{t('second_step.title')}</Text>
        <Text style={[styles.body, { color: theme.textSoft }]}>
          {method === 'email' ? t('second_step.email_body', { email: challenge?.email_hint ?? '' }) : t(recovery ? 'second_step.recovery_body' : 'second_step.app_body')}
        </Text>
        <NeuInput
          key={method}
          label={t(recovery ? 'second_step.recovery_label' : 'second_step.code_label')}
          variant={recovery ? 'text' : 'number'}
          autoCapitalize={recovery ? 'characters' : 'none'}
          autoCorrect={false}
          autoComplete={recovery ? 'off' : 'one-time-code'}
          textContentType={recovery ? 'none' : 'oneTimeCode'}
          autoFocus
          value={code}
          onChangeText={(v) => setCode(cleanCode(method, v))}
          onSubmitEditing={() => void submit()}
        />
        {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
        <Text style={[styles.meta, { color: theme.textSoft }]}>
          {locked ? null : `${t('second_step.attempts_left', { count: attempts })} · `}{t('second_step.expires_at', { time: formatDateTime(challenge?.expires_at, i18n.language) })}
        </Text>
        <NeuButton title={t('second_step.verify')} onPress={() => void submit()} loading={busy} disabled={!codeReady(method, code)} fullWidth />

        {method === 'totp' ? null : <NeuButton title={t('second_step.use_app')} variant="ghost" onPress={() => use('totp')} />}
        {!recovery && challenge?.methods.includes('recovery') ? <NeuButton title={t('second_step.use_recovery')} variant="ghost" onPress={() => use('recovery')} /> : null}
        {challenge?.methods.includes('email') ? (
          <>
            <NeuButton
              title={wait > 0 ? t('second_step.email_wait', { seconds: wait }) : t(emailed ? 'second_step.email_again' : 'second_step.email_me')}
              variant="ghost"
              loading={sending}
              disabled={wait > 0 || emailOff}
              onPress={() => void sendEmail()}
            />
            {emailed ? <InlineMessage kind="ok">{t('second_step.email_sent', { email: challenge.email_hint ?? '' })}</InlineMessage> : null}
          </>
        ) : null}
        <NeuButton title={t('auth.back_to_signin')} variant="secondary" onPress={back} disabled={busy} />
      </GlassCard>
    </Screen>
  );
}

const styles = StyleSheet.create({
  center: { justifyContent: 'center', alignItems: 'center' },
  toggles: { position: 'absolute', top: 16, right: 16, flexDirection: 'row' },
  logoBar: { alignItems: 'center', marginBottom: 20, marginTop: 48 },
  brand: { fontSize: FontSize.lg, fontFamily: Fonts.headingExtra, marginTop: 10 },
  card: { width: '100%', maxWidth: 440 },
  heading: { fontSize: FontSize.lg, fontFamily: Fonts.heading, marginBottom: 8 },
  body: { fontSize: FontSize.sm, fontFamily: Fonts.body, lineHeight: 20, marginBottom: 12 },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginVertical: 8 },
});
