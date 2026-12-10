import { Redirect } from 'expo-router';
import { ActivityIndicator, View } from 'react-native';

import { Colors } from '../constants/theme';
import { useAuth } from '../lib/auth';

/** Entry point: send the user to the right place for their sign-in state. */
export default function Index() {
  const { user, loading } = useAuth();

  if (loading) {
    return (
      <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: Colors.neuBase }}>
        <ActivityIndicator size="large" color={Colors.navy} />
      </View>
    );
  }
  if (!user) return <Redirect href="/login" />;
  if (user.must_change_password) return <Redirect href={"/change-password" as never} />;
  if (user.status === 'pending') return <Redirect href="/pending" />;
  if (user.status !== 'approved') return <Redirect href="/login" />;
  return <Redirect href="/(app)/dashboard" />;
}
