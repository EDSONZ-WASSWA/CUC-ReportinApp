import { useQueryClient } from '@tanstack/react-query';
import { router, usePathname } from 'expo-router';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { Modal, Platform } from 'react-native';

import { api } from '../../lib/api';
import { exemptFromMaintenance, gateNow, noteConfig, subscribeGate } from '../../lib/appGate';
import { APP_CLIENT, APP_VERSION } from '../../lib/appInfo';
import { releaseToReload } from '../../lib/appVersion';
import { useAuth } from '../../lib/auth';
import type { AppConfig } from '../../lib/config';
import { useAppLock } from '../applock/useAppLock';
import { MaintenanceScreen } from './MaintenanceScreen';
import { UpdateScreen } from './UpdateScreen';

const POLL_MS = 60_000;
const RELOADED_KEY = 'app.reloaded_for';

/** What stands in front of the whole app: the app lock, then maintenance, then a needed update (L274, L279). */
export function AppGate() {
  const gate = useSyncExternalStore(subscribeGate, gateNow, gateNow);
  const { user } = useAuth();
  const lock = useAppLock();
  const qc = useQueryClient();
  const pathname = usePathname();
  // The count of maintenance refusals when "Administrator sign-in" was pressed: one more brings the screen back.
  const [door, setDoor] = useState<number | null>(null);

  const maintenance = gate.maintenance && !exemptFromMaintenance(user?.roles) && !(!user && door === gate.refusals) ? gate.maintenance : null;
  const blocked = !!(gate.maintenance || gate.update);

  // `GET /config` is never refused: it says when it is over.
  useEffect(() => {
    if (!blocked) return undefined;
    const timer = setInterval(() => {
      void api<AppConfig>('config', { auth: false }).then((config) => noteConfig(config, APP_CLIENT, APP_VERSION)).catch(() => undefined);
    }, POLL_MS);
    return () => clearInterval(timer);
  }, [blocked]);

  const wasBlocked = useRef(false);
  useEffect(() => {
    if (wasBlocked.current && !blocked) void qc.invalidateQueries();
    wasBlocked.current = blocked;
  }, [blocked, qc]);

  // L274.4: an old web export reloads once; not under a report being filled in, then at the next screen.
  useEffect(() => {
    if (Platform.OS !== 'web' || pathname.startsWith('/forms/')) return;
    try {
      const release = releaseToReload(gate.release, APP_VERSION, window.localStorage.getItem(RELOADED_KEY));
      if (!release) return;
      window.localStorage.setItem(RELOADED_KEY, release);
      window.location.reload();
    } catch {
      // Without storage there is no guard against a loop, so no reload.
    }
  }, [gate.release, pathname]);

  const screen = lock ?? (maintenance ? (
    <MaintenanceScreen
      maintenance={maintenance}
      onStaffSignIn={user ? undefined : () => { setDoor(gate.refusals); router.replace('/login'); }}
    />
  ) : gate.update ? <UpdateScreen update={gate.update} version={APP_VERSION} /> : null);

  if (!screen) return null;
  return <Modal visible animationType="none" onRequestClose={() => undefined}>{screen}</Modal>;
}
