import { Redirect, router } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../constants/theme';
import { Enrolment } from '../features/security/Enrolment';
import { useAuth } from '../lib/auth';
import { useConfig } from '../lib/ConfigProvider';
import { homeFor } from '../lib/session';
import { useTheme } from '../lib/theme';
import { useConfirmedSignOut } from '../lib/useConfirmedSignOut';
import { BrandLogo } from '../ui/BrandLogo';
import { GlassCard } from '../ui/GlassCard';
import { LanguageToggle } from '../ui/LanguageToggle';
import { NeuButton } from '../ui/NeuButton';
import { Screen } from '../ui/Screen';
import { ThemeToggle } from '../ui/ThemeToggle';

/**
 * The forced set-up of the second step (L238.4): the session does nothing else until it is done, so the only
 * other way out is signing out.
 */
export default function EnrolSecondStepScreen() {
  const { user, loading, refresh } = useAuth();
  const { ask: leave, dialog } = useConfirmedSignOut(() => router.replace('/login'));
  const { t } = useTranslation();
  const { appName } = useConfig();
  const { theme } = useTheme();
  // Once the recovery codes are shown, the screen stays until they are ticked as saved.
  const [issued, setIssued] = useState(false);

  if (loading) return null;
  if (!user) return <Redirect href="/login" />;
  if (!issued && homeFor(user) !== '/enrol-second-step') return <Redirect href={homeFor(user) as never} />;

  const done = async () => {
    const now = await refresh();
    if (now && homeFor(now) === '/enrol-second-step') throw Object.assign(new Error(t('second_step.error.no_connection')), { status: 0 });
    router.replace(homeFor(now) as never);
  };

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
        <Text accessibilityRole="header" style={[styles.heading, { color: theme.text }]}>{t('second_step.enrol_title')}</Text>
        <Text style={[styles.body, { color: theme.textSoft }]}>{t('second_step.enrol_body')}</Text>
        <Text style={[styles.account, { color: theme.text }]}>{t('auth.change_password_signed_in_as', { name: user.name })}</Text>
        <Enrolment onIssued={() => setIssued(true)} onDone={done} />
        {issued ? null : <NeuButton title={t('common.sign_out')} variant="secondary" onPress={() => void leave()} />}
      </GlassCard>
      {dialog}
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
  account: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, marginBottom: 12 },
});
