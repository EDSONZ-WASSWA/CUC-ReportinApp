import { router } from 'expo-router';
import { StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, LightTheme } from '../../constants/theme';
import { useAuth } from '../../lib/auth';
import { GlassCard } from '../../ui/GlassCard';
import { NeuButton } from '../../ui/NeuButton';
import { Screen } from '../../ui/Screen';

export default function Profile() {
  const { user, signOut } = useAuth();

  return (
    <Screen>
      <View style={styles.page}>
        <Text style={styles.heading}>Profile</Text>
        <GlassCard>
          <Text style={styles.name}>{user?.name}</Text>
          <Text style={styles.detail}>{user?.email}</Text>
          <Text style={styles.detail}>{user?.phone}</Text>
          <Text style={styles.detailSoft}>Roles: {user?.roles.join(', ') || 'none yet'}</Text>
          <NeuButton
            title="Sign out"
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
  heading: { fontSize: FontSize.xl, fontWeight: '700', color: Colors.navy, marginBottom: 16 },
  name: { fontSize: FontSize.lg, fontWeight: '700', color: LightTheme.text },
  detail: { fontSize: FontSize.sm, color: LightTheme.text, marginTop: 4 },
  detailSoft: { fontSize: FontSize.xs, color: LightTheme.textSoft, marginTop: 8, marginBottom: 8 },
});
