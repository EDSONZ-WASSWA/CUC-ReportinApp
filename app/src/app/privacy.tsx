/** The privacy notice (L254.1), public: linked from sign-in and Profile. The text is a setting. */
import { useQuery } from '@tanstack/react-query';
import { router } from 'expo-router';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../constants/theme';
import { privacyText, type Privacy } from '../features/privacy/model';
import { api } from '../lib/api';
import { useConfDate } from '../lib/useConfDate';
import { useTheme } from '../lib/theme';
import { GlassCard } from '../ui/GlassCard';
import { NeuButton } from '../ui/NeuButton';
import { Screen } from '../ui/Screen';
import { LoadNotice, SkeletonBlock } from '../ui/states';

export default function PrivacyNotice() {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const date = useConfDate();
  const notice = useQuery({ queryKey: ['privacy'], queryFn: () => api<Privacy>('privacy') });
  const text = privacyText(notice.data, i18n.language);
  return (
    <Screen>
      <View style={styles.page}>
        <NeuButton title={t('common.back')} variant="ghost" flushStart onPress={() => (router.canGoBack() ? router.back() : router.replace('/'))} />
        <Text accessibilityRole="header" style={[styles.title, { color: theme.text }]}>{t('privacy.title')}</Text>
        <LoadNotice of={notice} />
        {notice.isLoading ? <SkeletonBlock lines={6} /> : null}
        {notice.data ? (
          <GlassCard>
            <Text style={[styles.body, { color: theme.text }]}>{text ?? t('privacy.placeholder')}</Text>
            {text && notice.data.updated_at ? <Text style={[styles.updated, { color: theme.textSoft }]}>{t('privacy.updated', { date: date.day(notice.data.updated_at, true) })}</Text> : null}
          </GlassCard>
        ) : null}
      </View>
    </Screen>
  );
}

const styles = StyleSheet.create({
  page: { width: '100%', maxWidth: 720, alignSelf: 'center' },
  title: { fontFamily: Fonts.heading, fontSize: FontSize.xl, marginBottom: 12 },
  body: { fontFamily: Fonts.body, fontSize: FontSize.base, lineHeight: 24 },
  updated: { fontFamily: Fonts.body, fontSize: FontSize.xs, marginTop: 12 },
});
