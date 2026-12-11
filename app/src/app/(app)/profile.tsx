import { router } from 'expo-router';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Spacing } from '../../constants/theme';
import { useAuth } from '../../lib/auth';
import { pushPreferences, setLocalPreferences, type ThemeMode } from '../../lib/preferences';
import { useTheme } from '../../lib/theme';
import { Avatar } from '../../ui/Avatar';
import i18n from '../../i18n';
import { GlassCard } from '../../ui/GlassCard';
import { NeuButton } from '../../ui/NeuButton';
import { NeuToggle } from '../../ui/NeuToggle';
import { Screen } from '../../ui/Screen';
import { SegmentedControl } from '../../ui/SegmentedControl';

const THEME_OPTIONS: { value: ThemeMode; label: string }[] = [
  { value: 'light', label: 'profile.theme_light' },
  { value: 'dark', label: 'profile.theme_dark' },
  { value: 'system', label: 'profile.theme_system' },
];

export default function Profile() {
  const { user, signOut } = useAuth();
  const { t } = useTranslation();
  const { theme, mode, setMode, liteLook, setLiteLook } = useTheme();
  const language = i18n.language === 'lg' ? 'lg' : 'en';

  const setLanguage = (next: 'en' | 'lg') => {
    void i18n.changeLanguage(next);
    void setLocalPreferences({ language: next });
    void pushPreferences({ language: next }).catch(() => undefined);
  };

  return (
    <Screen>
      <View style={styles.page}>
        <Text style={[styles.heading, { color: theme.text }]}>{t('profile.title')}</Text>

        <GlassCard style={styles.card}>
          <View style={styles.identity}>
            <Avatar name={user?.name ?? '?'} size={56} />
            <View style={{ flex: 1 }}>
              <Text style={[styles.name, { color: theme.text }]}>{user?.name}</Text>
              <Text style={[styles.detail, { color: theme.textSoft }]}>{user?.email}</Text>
              <Text style={[styles.detail, { color: theme.textSoft }]}>{user?.phone}</Text>
            </View>
          </View>
          <Text style={[styles.detailSoft, { color: theme.textSoft }]}>{user?.roles.join(', ')}</Text>
        </GlassCard>

        <Text style={[styles.section, { color: theme.text }]}>{t('profile.appearance_section')}</Text>
        <GlassCard style={styles.card}>
          <Text style={[styles.controlLabel, { color: theme.textSoft }]}>{t('profile.language')}</Text>
          <SegmentedControl
            options={[{ value: 'en', label: 'English' }, { value: 'lg', label: 'Luganda' }]}
            value={language}
            onChange={(v) => setLanguage(v as 'en' | 'lg')}
          />
          <Text style={[styles.controlLabel, { color: theme.textSoft }]}>{t('profile.theme')}</Text>
          <SegmentedControl
            options={THEME_OPTIONS.map((o) => ({ value: o.value, label: t(o.label) }))}
            value={mode}
            onChange={(v) => setMode(v as ThemeMode)}
          />
          <NeuToggle
            label={t('profile.lite_look')}
            hint={t('profile.lite_look_hint')}
            value={liteLook}
            onChange={setLiteLook}
          />
        </GlassCard>

        <Text style={[styles.section, { color: theme.text }]}>{t('profile.account_section')}</Text>
        <GlassCard style={styles.card}>
          <NeuButton
            title={t('common.sign_out')}
            variant="secondary"
            onPress={async () => {
              await signOut();
              router.replace('/login');
            }}
          />
        </GlassCard>
      </View>
    </Screen>
  );
}

const styles = StyleSheet.create({
  page: { width: '100%', maxWidth: 720, alignSelf: 'center' },
  heading: { fontSize: FontSize.xl, fontFamily: Fonts.heading, marginBottom: 16 },
  card: { marginBottom: Spacing(3) },
  identity: { flexDirection: 'row', alignItems: 'center', gap: 14, marginBottom: 8 },
  name: { fontSize: FontSize.lg, fontFamily: Fonts.heading },
  detail: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 2 },
  detailSoft: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 6 },
  section: { fontSize: FontSize.base, fontFamily: Fonts.heading, marginTop: 6, marginBottom: 8 },
  controlLabel: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, marginBottom: 6 },
  rolesNote: { fontSize: FontSize.xs, fontFamily: Fonts.body },
});
