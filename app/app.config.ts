import { execSync } from 'node:child_process';
import type { ConfigContext, ExpoConfig } from 'expo/config';

import brand from './brand.json';
import pkg from './package.json';

/**
 * L274.4: the release this export was made from, as `deploy/build-package.sh` writes it into `release.json`
 * (package.json's version and the short commit). `APP_COMMIT` overrides it for a build outside git.
 */
function release(): { version: string; commit?: string } {
  let commit = process.env.APP_COMMIT;
  try {
    commit ||= execSync('git rev-parse --short HEAD', { stdio: ['ignore', 'pipe', 'ignore'] }).toString().trim();
  } catch {
    // no git: the web app then never reloads for a new release
  }
  return { version: pkg.version, ...(commit ? { commit } : {}) };
}

/**
 * L270.1: source maps go to Sentry during a native build, once `SENTRY_ORG`, `SENTRY_PROJECT` and the secret
 * `SENTRY_AUTH_TOKEN` are in the build environment. Without them the plugin is left out and nothing is uploaded.
 */
const sentryPlugin: NonNullable<ExpoConfig['plugins']> =
  process.env.SENTRY_ORG && process.env.SENTRY_PROJECT
    ? [['@sentry/react-native/expo', { url: process.env.SENTRY_URL ?? 'https://sentry.io/', organization: process.env.SENTRY_ORG, project: process.env.SENTRY_PROJECT }]]
    : [];

/**
 * Expo config. Build-time brand values (native app name, slug, URL scheme, splash colours) come from
 * `brand.json`, which each deployment fills in: they cannot change at run time, so they are build
 * configuration, not database settings (L15). Names shown inside the app come from `GET /config`.
 */
export default ({ config }: ConfigContext): ExpoConfig => ({
  ...config,
  name: brand.name,
  slug: brand.slug,
  version: '1.0.0',
  // Both orientations (L33): landscape paper forms suggest turning the phone (ui/RotateHint).
  orientation: 'default',
  icon: './assets/images/icon.png',
  scheme: brand.scheme,
  userInterfaceStyle: 'automatic',
  ios: {
    icon: './assets/expo.icon',
  },
  android: {
    adaptiveIcon: {
      backgroundColor: brand.adaptiveIconBackgroundColor,
      foregroundImage: './assets/images/android-icon-foreground.png',
      backgroundImage: './assets/images/android-icon-background.png',
      monochromeImage: './assets/images/android-icon-monochrome.png',
    },
    predictiveBackGestureEnabled: false,
  },
  web: {
    output: 'single',
    favicon: './assets/images/favicon.png',
  },
  plugins: [
    'expo-router',
    [
      'expo-splash-screen',
      {
        backgroundColor: brand.splashBackgroundColor,
        image: './assets/images/splash-icon.png',
        imageWidth: 76,
      },
    ],
    'expo-secure-store',
    'expo-sharing',
    'expo-localization',
    ['expo-local-authentication', { faceIDPermission: 'Allow $(PRODUCT_NAME) to use Face ID to unlock the app.' }],
    ...sentryPlugin,
  ],
  experiments: {
    typedRoutes: true,
    reactCompiler: true,
  },
  extra: {
    ...config.extra,
    release: release(),
    router: {
      asyncRoutes: true,
    },
    // Local/dev override so a build can point at a non-default API host
    // (e.g. E2E_API_BASE_URL=http://127.0.0.1:8001/api/v1 npx expo export).
    ...(process.env.E2E_API_BASE_URL ? { apiBaseUrl: process.env.E2E_API_BASE_URL } : {}),
  },
});
