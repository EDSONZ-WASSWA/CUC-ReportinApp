import { router, usePathname, type ErrorBoundaryProps } from 'expo-router';
import { useEffect, useState } from 'react';
import { Platform, StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { deviceOnline } from '../lib/deviceOnline';
import { captureError } from '../lib/sentry';
import { useTheme } from '../lib/theme';
import { NeuButton } from './NeuButton';
import { ErrorState } from './states';

/**
 * L235.1: what shows when a signed-in screen cannot be drawn, so it is never blank. A screen whose script could not
 * be fetched reads as not saved on this device (or, with a connection, as a server that is not answering).
 */
export function RouteErrorBoundary({ error, retry }: ErrorBoundaryProps) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const pathname = usePathname();
  const [failedAt] = useState(pathname);
  const script = error.name === 'AsyncRequireError';

  // A boundary swallows the error, so the crash reporter is told here. A script that was not fetched is not a bug.
  useEffect(() => {
    if (!script) captureError(error);
  }, [error, script]);

  // Leaving the screen (Back, or Home below) clears the error.
  useEffect(() => {
    if (pathname !== failedAt) void retry();
  }, [pathname, failedAt, retry]);

  const tryAgain = () => {
    // A failed script stays failed for the life of the page (React keeps the refusal), so only a reload fetches it.
    if (script && Platform.OS === 'web' && deviceOnline()) window.location.reload();
    else void retry();
  };
  const message = !script ? 'states.screen_failed' : deviceOnline() ? 'auth.server_unavailable' : 'states.page_not_stored';

  return (
    <View style={[styles.page, { backgroundColor: theme.page }]}>
      <ErrorState message={t(message)} onRetry={tryAgain} />
      <NeuButton title={t('nav.home')} variant="ghost" onPress={() => router.replace('/(app)/dashboard' as never)} />
    </View>
  );
}

const styles = StyleSheet.create({
  page: { flex: 1, justifyContent: 'center', alignItems: 'center', padding: 24 },
});
