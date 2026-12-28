import { Redirect, Slot, usePathname } from 'expo-router';

import { mayOpen } from '../../../lib/adminAccess';
import { useAuth } from '../../../lib/auth';

/** G8, L228: every `/admin` page is guarded by the permission it needs; anyone else goes to Home. */
export default function AdminLayout() {
  const { can } = useAuth();
  const pathname = usePathname();
  // The pathname can already be the next page's while this layout is leaving: only admin paths are judged.
  if (!mayOpen(pathname, can)) return <Redirect href="/(app)/dashboard" />;
  return <Slot />;
}
