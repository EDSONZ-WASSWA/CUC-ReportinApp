import { Redirect } from 'expo-router';

/** Registrations moved into the console (L250.3); older links still arrive here. */
export default function Approvals() {
  return <Redirect href="/(app)/admin/approvals" />;
}
