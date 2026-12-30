import { Redirect, useLocalSearchParams } from 'expo-router';
import { Modal } from 'react-native';

import { LockScreen } from '../../../features/applock/LockScreen';
import { MaintenanceScreen } from '../../../features/gate/MaintenanceScreen';
import { UpdateScreen } from '../../../features/gate/UpdateScreen';
import { useAuth } from '../../../lib/auth';
import { galleryAllowed } from '../../../lib/gallery-guard';

const nothing = () => undefined;

/**
 * The phone-only screens that stand in front of the app (L274.4, L279), so a browser can show them for review:
 * `?show=locked|setup|warn|update|maintenance`. Development builds and the IT admin only, as the gallery.
 */
export default function BlockingGallery() {
  const { user } = useAuth();
  const { show } = useLocalSearchParams<{ show?: string }>();
  if (!galleryAllowed({ roles: user?.roles ?? [], dev: __DEV__, flag: process.env.EXPO_PUBLIC_GALLERY })) {
    return <Redirect href="/(app)/dashboard" />;
  }
  return (
    <Modal visible animationType="none" onRequestClose={nothing}>
      {show === 'update' ? (
        <UpdateScreen update={{ min_version: '1.2.0', store_url: 'https://store.example.test/app' }} version="1.0.0+42" />
      ) : show === 'maintenance' ? (
        <MaintenanceScreen maintenance={{ message: { en: 'We are updating the system.', lg: null }, started_at: '2026-12-29T18:00:00+03:00', expected_end_at: '2026-12-29T19:00:00+03:00' }} onStaffSignIn={nothing} />
      ) : (
        <LockScreen kind={show === 'setup' || show === 'warn' ? show : 'locked'} onUnlock={nothing} onContinue={nothing} onSignOut={nothing} />
      )}
    </Modal>
  );
}
