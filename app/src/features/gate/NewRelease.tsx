/**
 * L283.10: on the web a new release does not interrupt work. A banner offers Reload; the app reloads by itself
 * only at a cold start, or when the user next goes to Home. A forced update (426) is AppGate's.
 */
import { usePathname } from 'expo-router';
import { useEffect, useRef, useSyncExternalStore } from 'react';
import { Platform, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { gateNow, subscribeGate } from '../../lib/appGate';
import { APP_VERSION } from '../../lib/appInfo';
import { releaseToReload, reloadsByItself, type Release } from '../../lib/appVersion';
import { useAuth } from '../../lib/auth';
import { homePath } from '../../lib/nav';
import { useTheme } from '../../lib/theme';
import { NeuButton } from '../../ui/NeuButton';

const RELOADED_KEY = 'app.reloaded_for';
const STARTED = Date.now();

/** The release still to reload for. Without storage there is no guard against a loop, so none. */
function wantedRelease(release: Release | null): string | null {
  if (Platform.OS !== 'web' || !release) return null;
  try {
    return releaseToReload(release, APP_VERSION, window.localStorage.getItem(RELOADED_KEY));
  } catch {
    return null;
  }
}

function reload(release: string) {
  try {
    window.localStorage.setItem(RELOADED_KEY, release);
  } catch {
    return;
  }
  window.location.reload();
}

export function NewRelease() {
  const { release } = useSyncExternalStore(subscribeGate, gateNow, gateNow);
  const pathname = usePathname();
  const { user, can } = useAuth();
  const home = homePath(user?.roles ?? [], can);
  const { t } = useTranslation();
  const { theme } = useTheme();
  const wanted = wantedRelease(release);
  const seen = useRef(false);
  const from = useRef(pathname);

  useEffect(() => {
    const firstRelease = !!release && !seen.current;
    if (release) seen.current = true;
    const previous = from.current;
    from.current = pathname;
    if (wanted && reloadsByItself({ firstRelease, sinceStart: Date.now() - STARTED, from: previous, to: pathname, home })) reload(wanted);
  }, [release, wanted, pathname, home]);

  if (!wanted) return null;
  return (
    <View style={{ backgroundColor: theme.page }} {...({ dataSet: { chrome: '1' } } as object)}>
      <View accessibilityRole="alert" style={[styles.bar, { backgroundColor: theme.infoBg, borderColor: theme.border }]}>
        <Text style={[styles.text, { color: theme.text }]}>{t('new_release.title')}</Text>
        <NeuButton title={t('new_release.reload')} onPress={() => reload(wanted)} />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  bar: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'center', gap: 12, paddingHorizontal: 16, paddingVertical: 8, borderBottomWidth: 1 },
  text: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm, flexShrink: 1 },
});
