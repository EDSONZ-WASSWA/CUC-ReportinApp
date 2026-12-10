import { router } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, TextInput } from 'react-native';

import { Colors, FontSize } from '../constants/theme';
import { api } from '../lib/api';
import { useAuth } from '../lib/auth';
import { NeuButton } from '../ui/NeuButton';
import { Screen } from '../ui/Screen';

/** Forced after a password reset (must_change_password) — the API 403s everything else until done. */
export default function ChangePasswordScreen() {
  const { user, refresh } = useAuth();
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
      setError(e instanceof Error ? e.message : 'Could not change password');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Screen>
      <Text style={styles.title}>Set a new password</Text>
      <Text style={styles.hint}>Hi {user?.name ?? ''} — the office issued a temporary password. Choose your own to continue.</Text>
      <TextInput value={current} onChangeText={setCurrent} placeholder="Temporary / current password" placeholderTextColor={Colors.inkSoft} style={styles.input} secureTextEntry />
      <TextInput value={next} onChangeText={setNext} placeholder="New password" placeholderTextColor={Colors.inkSoft} style={styles.input} secureTextEntry />
      <TextInput value={confirm} onChangeText={setConfirm} placeholder="Repeat new password" placeholderTextColor={Colors.inkSoft} style={styles.input} secureTextEntry />
      {error ? <Text style={styles.error}>{error}</Text> : null}
      <NeuButton title={busy ? 'Saving…' : 'Save and continue'} disabled={busy || !current || !next || next !== confirm} onPress={() => void submit()} />
    </Screen>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy, marginBottom: 8 },
  hint: { color: Colors.inkSoft, marginBottom: 16 },
  input: {
    borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 12, paddingHorizontal: 12,
    paddingVertical: 12, color: Colors.ink, backgroundColor: 'rgba(255,255,255,0.8)', marginBottom: 10,
  },
  error: { color: Colors.danger, marginBottom: 8 },
});
