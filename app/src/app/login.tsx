import { Link, Redirect, router, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize, Fonts } from '../constants/theme';
import { ApiError } from '../lib/api';
import { shortDate } from '../lib/calendar';
import { useAuth } from '../lib/auth';
import { useConfig } from '../lib/ConfigProvider';
import { HelpContactLines } from '../features/privacy/HelpContactLines';
import { helpLines } from '../features/privacy/model';
import { Modal } from '../ui/Modal';
import { takeReturnTo } from '../lib/return-to';
import { homeFor, sessionEndNotice } from '../lib/session';
import { waitingPeople } from '../offline/person';
import { useTheme } from '../lib/theme';
import { BrandLogo } from '../ui/BrandLogo';
import { GlassCard } from '../ui/GlassCard';
import { LanguageToggle } from '../ui/LanguageToggle';
import { NeuButton } from '../ui/NeuButton';
import { NeuInput } from '../ui/NeuInput';
import { Screen } from '../ui/Screen';
import { ThemeToggle } from '../ui/ThemeToggle';

const SESSION_END_TEXT = {
  idle: 'auth.signed_out_idle',
  ended: 'auth.session_ended',
  lock_failed: 'app_lock.signed_out_failed',
  no_screen_lock: 'app_lock.signed_out_no_lock',
} as const;

export default function Login() {
  const { signIn, user: signedIn, offline, serverDown, closed, suspended } = useAuth();
  // L205: opened with no connection and no stored user; if `/me` answers later, the app opens by itself.
  const [openedOffline] = useState(offline);
  // L206: whose unsent changes are waiting on this device.
  const [waiting, setWaiting] = useState<{ id: number; name: string }[]>([]);
  useEffect(() => {
    void waitingPeople().then(setWaiting);
  }, [closed]);
  const { reset, expired } = useLocalSearchParams<{ reset?: string; expired?: string }>();
  const { t, i18n } = useTranslation();
  const { appName, config } = useConfig();
  const { theme } = useTheme();
  const [identifier, setIdentifier] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // L255: the help link shows only while a contact is set.
  const help = helpLines(config.organisation.help);
  const [helpOpen, setHelpOpen] = useState(false);

  async function submit() {
    setError(null);
    setBusy(true);
    try {
      const user = await signIn(identifier.trim(), password);
      if (!user) {
        setPassword('');
        router.push('/second-step' as never);
        return;
      }
      const home = homeFor(user);
      // A visitor sent here from a verify link (D13) goes back to it, once the account may use the app.
      const back = home === '/(app)/dashboard' ? takeReturnTo() : null;
      router.replace((back ?? home) as never);
    } catch (e) {
      if (e instanceof ApiError && e.code === 'temporary_password_expired') setError(t('auth.temporary_password_expired'));
      else if (e instanceof ApiError && e.status === 0) setError(t('auth.no_connection'));
      else setError(e instanceof ApiError ? e.message : t('common.error_generic'));
    } finally {
      setBusy(false);
    }
  }

  if (openedOffline && !busy && signedIn && homeFor(signedIn) !== '/login') return <Redirect href={homeFor(signedIn) as never} />;

  return (
    <Screen style={styles.center}>
      <View style={styles.toggles}>
        <LanguageToggle />
        <ThemeToggle />
      </View>
      <View style={styles.logoBar}>
        <BrandLogo size={72} />
        <Text style={[styles.brand, { color: theme.text }]}>{appName}</Text>
        {config.organisation.name ? <Text style={[styles.brandSub, { color: theme.textSoft }]}>{config.organisation.name}</Text> : null}
      </View>

      <GlassCard style={styles.card}>
        <Text style={[styles.heading, { color: theme.text }]}>{t('auth.login_title', { app: appName })}</Text>
        {reset === '1' && !error ? <Text accessibilityRole="alert" style={[styles.successBanner, { color: theme.accent, backgroundColor: theme.infoBg }]}>{t('auth.reset_success')}</Text> : null}
        {sessionEndNotice() && !error ? <Text accessibilityRole="alert" style={[styles.successBanner, { color: theme.accent, backgroundColor: theme.infoBg }]}>{t(SESSION_END_TEXT[sessionEndNotice()!])}</Text> : null}
        {expired === '1' && !error ? <Text accessibilityRole="alert" style={[styles.errorBanner, { color: theme.danger, backgroundColor: theme.dangerBg }]}>{t('second_step.error.challenge_expired')}</Text> : null}
        {offline && !error ? <Text accessibilityRole="alert" style={[styles.successBanner, { color: theme.accent, backgroundColor: theme.infoBg }]}>{t(serverDown ? 'auth.server_unavailable' : 'auth.no_connection')}</Text> : null}
        {waiting.map(({ id, name }) => <Text key={id} style={[styles.successBanner, { color: theme.accent, backgroundColor: theme.infoBg }]}>{t('auth.unsent_waiting', { name })}</Text>)}
        {suspended ? (
          <Text accessibilityRole="alert" style={[styles.errorBanner, { color: theme.danger, backgroundColor: theme.dangerBg }]}>
            {suspended.until ? t('auth.account_suspended_until', { date: shortDate(suspended.until.slice(0, 10), i18n.language) }) : t('auth.account_suspended')}
          </Text>
        ) : null}
        {closed && !suspended ? <Text accessibilityRole="alert" style={[styles.errorBanner, { color: theme.danger, backgroundColor: theme.dangerBg }]}>{t('auth.account_closed')}</Text> : null}
        {error && !closed && !suspended ? <Text style={[styles.errorBanner, { color: theme.danger, backgroundColor: theme.dangerBg }]}>{error}</Text> : null}
        <NeuInput
          label={t('auth.identifier_label')}
          placeholder={t('auth.identifier_placeholder')}
          autoCapitalize="none"
          autoCorrect={false}
          keyboardType="email-address"
          value={identifier}
          onChangeText={setIdentifier}
        />
        <NeuInput label={t('common.password')} secureTextEntry value={password} onChangeText={setPassword} onSubmitEditing={submit} />
        <NeuButton title={busy ? t('auth.signing_in') : t('common.sign_in')} onPress={submit} loading={busy} disabled={!identifier.trim() || !password} />
        <Link href={'/forgot-password' as never} style={[styles.link, { color: theme.link }]} accessibilityRole="link">
          {t('auth.forgot_link')}
        </Link>
        <Link href="/register" style={[styles.link, { color: theme.link }]}>
          {t('auth.need_account')}
        </Link>
        <View style={styles.footer}>
          {help.length > 0 ? (
            <Pressable accessibilityRole="button" onPress={() => setHelpOpen(true)}>
              <Text style={[styles.link, { color: theme.link }]}>{t('privacy.help')}</Text>
            </Pressable>
          ) : null}
          <Link href={'/privacy' as never} style={[styles.link, { color: theme.link }]} accessibilityRole="link">
            {t('privacy.title')}
          </Link>
        </View>
      </GlassCard>
      <Modal visible={helpOpen} title={t('privacy.help')} onClose={() => setHelpOpen(false)}>
        <HelpContactLines lines={help} />
      </Modal>
    </Screen>
  );
}

const styles = StyleSheet.create({
  center: { justifyContent: 'center', alignItems: 'center' },
  toggles: { position: 'absolute', top: 16, right: 16, flexDirection: 'row' },
  logoBar: { alignItems: 'center', marginBottom: 24 },
  brand: { fontSize: FontSize.xl, fontFamily: Fonts.headingExtra, color: Colors.navy, marginTop: 12 },
  brandSub: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 2 },
  card: { width: '100%', maxWidth: 420 },
  footer: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'center', columnGap: 24 },
  heading: { fontSize: FontSize.lg, fontFamily: Fonts.heading, marginBottom: 16 },
  errorBanner: {
    borderRadius: 12,
    padding: 10,
    marginBottom: 12,
    overflow: 'hidden',
    fontFamily: Fonts.body,
  },
  successBanner: {
    borderRadius: 12,
    padding: 10,
    marginBottom: 12,
    overflow: 'hidden',
    fontFamily: Fonts.body,
  },
  link: { color: Colors.teal, textAlign: 'center', marginTop: 6, paddingVertical: 12, fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
});
