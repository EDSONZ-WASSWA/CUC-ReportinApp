import { router, useLocalSearchParams } from 'expo-router';
import { StyleSheet, Text } from 'react-native';

import { Colors, FontSize, LightTheme } from '../constants/theme';
import { useAuth } from '../lib/auth';
import { GlassCard } from '../ui/GlassCard';
import { NeuButton } from '../ui/NeuButton';
import { Screen } from '../ui/Screen';

export default function Pending() {
  const { user, signOut, refresh } = useAuth();
  const { fresh } = useLocalSearchParams<{ fresh?: string }>();

  return (
    <Screen style={styles.center}>
      <GlassCard style={styles.card}>
        <Text style={styles.icon}>⏳</Text>
        <Text style={styles.heading}>{fresh ? 'Registration received' : 'Awaiting approval'}</Text>
        <Text style={styles.body}>
          {user?.name ? `Hello ${user.name}. ` : ''}Your account is waiting for a conference officer to review it.
          You will be able to use the app as soon as it is approved.
        </Text>
        <NeuButton
          title="Check again"
          variant="secondary"
          onPress={async () => {
            await refresh();
            if (user?.status === 'approved') router.replace('/(app)/dashboard');
          }}
        />
        <NeuButton
          title="Sign out"
          variant="secondary"
          onPress={async () => {
            await signOut();
            router.replace('/login');
          }}
        />
      </GlassCard>
    </Screen>
  );
}

const styles = StyleSheet.create({
  center: { justifyContent: 'center', alignItems: 'center' },
  card: { width: '100%', maxWidth: 420, alignItems: 'center' },
  icon: { fontSize: 44, marginBottom: 10 },
  heading: { fontSize: FontSize.xl, fontWeight: '700', color: Colors.navy, marginBottom: 8, textAlign: 'center' },
  body: { fontSize: FontSize.base, color: LightTheme.text, textAlign: 'center', marginBottom: 18, lineHeight: 22 },
});
