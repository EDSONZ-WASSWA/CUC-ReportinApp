import { useQueryClient } from '@tanstack/react-query';
import { router } from 'expo-router';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { Modal } from 'react-native';

import { api } from '../../lib/api';
import { exemptFromMaintenance, gateNow, noteConfig, subscribeGate } from '../../lib/appGate';
import { APP_CLIENT, APP_VERSION } from '../../lib/appInfo';
import { useAuth } from '../../lib/auth';
import type { AppConfig } from '../../lib/config';
import { useAppLock } from '../applock/useAppLock';
import { MaintenanceScreen } from './MaintenanceScreen';
import { UpdateScreen } from './UpdateScreen';

const POLL_MS = 60_000;

/** What stands in front of the whole app: the app lock, then maintenance, then a needed update (L274, L279). */
export function AppGate() {
  const gate = useSyncExternalStore(subscribeGate, gateNow, gateNow);
  const { user } = useAuth();
  const lock = useAppLock();
  const qc = useQueryClient();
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

  const screen = lock ?? (maintenance ? (
    <MaintenanceScreen
      maintenance={maintenance}
      onStaffSignIn={user ? undefined : () => { setDoor(gate.refusals); router.replace('/login'); }}
    />
  ) : gate.update ? <UpdateScreen update={gate.update} version={APP_VERSION} /> : null);

  if (!screen) return null;
  return <Modal visible animationType="none" onRequestClose={() => undefined}>{screen}</Modal>;
}
