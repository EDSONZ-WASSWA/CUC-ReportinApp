import { StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, LightTheme } from '../../constants/theme';
import { useAuth } from '../../lib/auth';
import { GlassCard } from '../../ui/GlassCard';
import { Screen } from '../../ui/Screen';

export default function Dashboard() {
  const { user } = useAuth();
  const posting = user?.postings[0];

  return (
    <Screen>
      <View style={styles.page}>
        <Text style={styles.greeting}>Welcome, {user?.name}</Text>
        <Text style={styles.sub}>
          {posting ? `${posting.position === 'district_pastor' ? 'District Pastor' : 'Associate Pastor'} — ${posting.district.name}, ${posting.zone.name}` : user?.conference?.name}
        </Text>
        <GlassCard style={styles.card}>
          <Text style={styles.cardHeading}>Your reports</Text>
          <Text style={styles.cardBody}>
            The forms engine is being built. Soon this page will show the reports due for your district, their
            status badges, and one-tap continuation of your current draft.
          </Text>
        </GlassCard>
      </View>
    </Screen>
  );
}

const styles = StyleSheet.create({
  page: { width: '100%', maxWidth: 720, alignSelf: 'center' },
  greeting: { fontSize: FontSize.xl, fontWeight: '700', color: Colors.navy },
  sub: { fontSize: FontSize.sm, color: LightTheme.textSoft, marginTop: 2, marginBottom: 16 },
  card: { marginBottom: 16 },
  cardHeading: { fontSize: FontSize.base, fontWeight: '700', color: LightTheme.text, marginBottom: 6 },
  cardBody: { fontSize: FontSize.sm, color: LightTheme.textSoft, lineHeight: 20 },
});
