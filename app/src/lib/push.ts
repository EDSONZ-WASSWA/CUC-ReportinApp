/**
 * Push registration after login (spec: Expo push for native, Web Push VAPID for
 * browsers, in-app inbox always). Everything degrades silently — a device that
 * cannot do push just keeps the inbox.
 */
import { Platform } from 'react-native';

import { pushHref } from '../features/notifications/href';
import { api } from './api';

async function registerNative(): Promise<void> {
  // expo-notifications is native-only; dynamic require keeps web bundles clean.
  const Notifications = await import('expo-notifications');
  const Device = await import('expo-device');
  if (!Device.isDevice) return; // emulators get no real push token

  const { status } = await Notifications.requestPermissionsAsync();
  if (status !== 'granted') return;

  const token = await Notifications.getExpoPushTokenAsync();
  await api('devices', {
    method: 'POST',
    body: { token: token.data, platform: Platform.OS === 'ios' ? 'ios' : 'android' },
  });
}

function b64ToUint8(base64: string): Uint8Array {
  const padding = '='.repeat((4 - (base64.length % 4)) % 4);
  const raw = atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'));
  return Uint8Array.from([...raw].map((c) => c.charCodeAt(0)));
}

async function registerWeb(): Promise<void> {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator) || !('PushManager' in window)) return;

  const { web_push } = await api<{ web_push: { enabled: boolean; vapid_public_key: string | null } }>('push/config');
  if (!web_push.enabled || !web_push.vapid_public_key) return; // server has push off — inbox only

  const registration = await navigator.serviceWorker.register('/push-sw.js');
  const subscription = await registration.pushManager.subscribe({
    userVisibleOnly: true,
    applicationServerKey: b64ToUint8(web_push.vapid_public_key).buffer as ArrayBuffer,
  });
  const json = subscription.toJSON();
  await api('devices', {
    method: 'POST',
    body: {
      token: json.endpoint,
      platform: 'web',
      endpoint: json.endpoint,
      keys: json.keys,
    },
  });
}

/** Call after login and on app start with a valid session. Never throws. */
export async function registerForPush(): Promise<void> {
  try {
    if (Platform.OS === 'web') {
      await registerWeb();
    } else {
      await registerNative();
    }
  } catch {
    // Push is best-effort; the inbox still receives everything.
  }
}

/** Deep-link on push tap (native): a report or an announcement. Returns an unsubscribe function. */
export async function listenForPushTaps(open: (href: string) => void): Promise<() => void> {
  if (Platform.OS === 'web') return () => {};
  const Notifications = await import('expo-notifications');
  const sub = Notifications.addNotificationResponseReceivedListener((response) => {
    const href = pushHref(response.notification.request.content.data);
    if (href) open(href);
  });
  return () => sub.remove();
}
