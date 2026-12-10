import { Link, router } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, LightTheme } from '../constants/theme';
import { ApiError } from '../lib/api';
import { useAuth } from '../lib/auth';
import { GlassCard } from '../ui/GlassCard';
import { NeuButton } from '../ui/NeuButton';
import { NeuInput } from '../ui/NeuInput';
import { Screen } from '../ui/Screen';

export default function Login() {
  const { signIn } = useAuth();
  const [identifier, setIdentifier] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function submit() {
    setError(null);
    setBusy(true);
    try {
      const user = await signIn(identifier.trim(), password);
      router.replace((user.must_change_password ? '/change-password' : user.status === 'pending' ? '/pending' : '/(app)/dashboard') as never);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'Sign-in failed. Please try again.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <Screen style={styles.center}>
      <View style={styles.logoBar}>
        <View style={styles.logoMark}>
          <Text style={styles.logoText}>SDA</Text>
        </View>
        <Text style={styles.brand}>CUC Reporting</Text>
        <Text style={styles.brandSub}>Central Uganda Conference</Text>
      </View>

      <GlassCard style={styles.card}>
        <Text style={styles.heading}>Sign in</Text>
        {error ? <Text style={styles.errorBanner}>{error}</Text> : null}
        <NeuInput
          label="Email or phone"
          autoCapitalize="none"
          autoCorrect={false}
          keyboardType="email-address"
          value={identifier}
          onChangeText={setIdentifier}
        />
        <NeuInput label="Password" secureTextEntry value={password} onChangeText={setPassword} onSubmitEditing={submit} />
        <NeuButton title="Sign in" onPress={submit} loading={busy} disabled={!identifier.trim() || !password} />
        <Link href="/register" style={styles.link}>
          New district pastor? Register here
        </Link>
      </GlassCard>
    </Screen>
  );
}

const styles = StyleSheet.create({
  center: { justifyContent: 'center', alignItems: 'center' },
  logoBar: { alignItems: 'center', marginBottom: 24 },
  logoMark: {
    width: 72,
    height: 72,
    borderRadius: 36,
    backgroundColor: Colors.navy,
    alignItems: 'center',
    justifyContent: 'center',
    marginBottom: 12,
  },
  logoText: { color: Colors.white, fontWeight: '800', fontSize: FontSize.lg },
  brand: { fontSize: FontSize.xl, fontWeight: '700', color: Colors.navy },
  brandSub: { fontSize: FontSize.sm, color: LightTheme.textSoft, marginTop: 2 },
  card: { width: '100%', maxWidth: 420 },
  heading: { fontSize: FontSize.lg, fontWeight: '700', color: LightTheme.text, marginBottom: 16 },
  errorBanner: {
    color: Colors.danger,
    backgroundColor: 'rgba(179, 38, 30, 0.08)',
    borderRadius: 12,
    padding: 10,
    marginBottom: 12,
    overflow: 'hidden',
  },
  link: { color: Colors.teal, textAlign: 'center', marginTop: 14, fontSize: FontSize.sm, fontWeight: '600' },
});
