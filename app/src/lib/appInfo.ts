/**
 * Which build this is. A phone sends its native version and build (`expo-application`); the web has none,
 * so it sends the release the export was made from, `<version>+<commit>` (app.config.ts `extra.release`).
 */
import * as Application from 'expo-application';
import Constants from 'expo-constants';
import { Platform } from 'react-native';

import { setAppIdentity } from './appHeaders';
import { versionHeader } from './appVersion';
import { clientFor } from './secondStep';

const release = (Constants.expoConfig?.extra as { release?: { version?: string; commit?: string } } | undefined)?.release;

export const APP_CLIENT = clientFor(Platform.OS);

export const APP_VERSION: string | null =
  Platform.OS === 'web'
    ? versionHeader(release?.version ?? Constants.expoConfig?.version, release?.commit)
    : versionHeader(Application.nativeApplicationVersion, Application.nativeBuildVersion);

setAppIdentity(APP_CLIENT, APP_VERSION);
