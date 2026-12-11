import { router } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize, Fonts } from '../constants/theme';
import { api } from '../lib/api';
import { useAuth } from '../lib/auth';
import { useTheme } from '../lib/theme';
import { GlassCard } from '../ui/GlassCard';
import { NeuButton } from '../ui/NeuButton';
import { NeuInput } from '../ui/NeuInput';
import { Screen } from '../ui/Screen';

/** Forced after a password reset (must_change_password) — the API 403s everything else until done. */
export default function ChangePasswordScreen() {
  const { refresh } = useAuth();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [confirm, setConfirm] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const submit = async () => {
    setBusy(true);
    setError(null);
    try {
      await api('auth/password', { method: 'POST', body: { current_password: current, password: next, password_confirmation: confirm } });
      await refresh();
      router.replace('/(app)/dashboard');
    } catch (e) {
      setError(e instanceof Error ? e.message : t('common.error_generic'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Screen>
      <GlassCard style={styles.card}>
        <Text style={[styles.title, { color: theme.text }]}>{t('auth.change_password_title')}</Text>
        <Text style={[styles.hint, { color: theme.textSoft }]}>{t('auth.change_password_body')}</Text>
        <NeuInput label={t('common.current_password')} secureTextEntry value={current} onChangeText={setCurrent} />
        <NeuInput label={t('common.new_password')} secureTextEntry value={next} onChangeText={setNext} />
        <NeuInput label={t('common.confirm_password')} secureTextEntry value={confirm} onChangeText={setConfirm} />
        {error ? <Text style={styles.error}>{error}</Text> : null}
        <NeuButton
          title={busy ? t('common.loading') : t('auth.change_password_submit')}
          disabled={busy || !current || !next || next !== confirm}
          onPress={() => void submit()}
        />
      </GlassCard>
    </Screen>
  );
}

const styles = StyleSheet.create({
  card: { width: '100%', maxWidth: 460, alignSelf: 'center', marginTop: 24 },
  title: { fontSize: FontSize.xl, fontFamily: Fonts.heading, marginBottom: 8 },
  hint: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginBottom: 16, lineHeight: 20 },
  error: { color: Colors.danger, marginBottom: 8, fontFamily: Fonts.body },
});
