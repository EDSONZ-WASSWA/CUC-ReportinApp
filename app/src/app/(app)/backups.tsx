import { Redirect } from 'expo-router';

/** Backups moved into the console (L250.3); older links still arrive here. */
export default function Backups() {
  return <Redirect href="/(app)/admin/backups" />;
}
