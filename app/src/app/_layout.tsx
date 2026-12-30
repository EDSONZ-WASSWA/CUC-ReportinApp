import { Inter_400Regular, Inter_500Medium, Inter_600SemiBold, Inter_700Bold } from '@expo-google-fonts/inter';
import {
  PlusJakartaSans_600SemiBold,
  PlusJakartaSans_700Bold,
  PlusJakartaSans_800ExtraBold,
} from '@expo-google-fonts/plus-jakarta-sans';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { useFonts } from 'expo-font';
import { Stack, useSegments } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { useEffect, useLayoutEffect } from 'react';
import { useTranslation } from 'react-i18next';

// First: the request headers and the crash reporter are in place before anything asks or fails.
import '../lib/appInfo';
import { initSentry, noteScreen, setSentryPerson } from '../lib/sentry';
import { AppGate } from '../features/gate/AppGate';
import { NewRelease } from '../features/gate/NewRelease';
import i18n from '../i18n';
import { setScreen } from '../lib/appHeaders';
import { screenPattern } from '../lib/appVersion';
import { AuthProvider, useAuth } from '../lib/auth';
import { ConfigProvider } from '../lib/ConfigProvider';
import { getLocalPreferences } from '../lib/preferences';
import { ThemeProvider, useTheme } from '../lib/theme';
import { ToastProvider, useToast } from '../ui/ToastProvider';
import { onRollupIgnored } from '../offline/send';
import { WebGlobalStyles } from '../ui/WebGlobalStyles';

initSentry();

const queryClient = new QueryClient({
  defaultOptions: {
    queries: { staleTime: 30_000, retry: 1, refetchOnWindowFocus: true },
    // L219: TanStack's default holds a mutation while the browser is offline: a save never reached the send queue,
    // and an edit would later go by itself (L209). Run it, and let it fail.
    mutations: { networkMode: 'always' },
  },
});

/** Keeps i18next aligned with the device choice pre-login and the account's language after it. */
function LanguageSync() {
  const { user } = useAuth();
  useEffect(() => {
    void getLocalPreferences().then((prefs) => {
      if (prefs.language) void i18n.changeLanguage(prefs.language);
    });
  }, []);
  useEffect(() => {
    if (user?.language) void i18n.changeLanguage(user.language);
  }, [user?.language]);
  return null;
}

/**
 * L270.5: the route pattern of the shown screen, for `X-App-Screen` and the crash breadcrumbs. A layout effect,
 * so it is set before the screen's own requests (made in passive effects) go out.
 */
function ScreenTracker() {
  const pattern = screenPattern(useSegments());
  const { user } = useAuth();
  useLayoutEffect(() => {
    setScreen(pattern);
    noteScreen(pattern);
  }, [pattern]);
  useLayoutEffect(() => {
    setSentryPerson(user);
  }, [user]);
  return null;
}

function ThemedStatusBar() {
  const { resolved } = useTheme();
  return <StatusBar style={resolved === 'dark' ? 'light' : 'dark'} />;
}

/** L307.4: a value typed offline into a field the weekly reports fill is not dropped without a word. */
function IgnoredValuesNotice() {
  const toast = useToast();
  const { t } = useTranslation();
  useEffect(() => onRollupIgnored((count) => toast.info(t('p11.rollup.ignored_offline', { count }))), [toast, t]);
  return null;
}

export default function RootLayout() {
  // Bundled fonts only (spec 7.1) — the google-fonts packages embed .ttf assets,
  // so the app makes zero runtime font requests.
  const [fontsLoaded] = useFonts({
    PlusJakartaSans_600SemiBold,
    PlusJakartaSans_700Bold,
    PlusJakartaSans_800ExtraBold,
    Inter_400Regular,
    Inter_500Medium,
    Inter_600SemiBold,
    Inter_700Bold,
  });

  if (!fontsLoaded) return null;

  return (
    <QueryClientProvider client={queryClient}>
      <AuthProvider>
        <ConfigProvider>
        <ThemeProvider>
          <LanguageSync />
          <WebGlobalStyles />
          <ToastProvider>
          <ScreenTracker />
          <ThemedStatusBar />
          <IgnoredValuesNotice />
          <NewRelease />
          <Stack screenOptions={{ headerShown: false, contentStyle: { backgroundColor: 'transparent' } }}>
            <Stack.Screen name="index" />
            <Stack.Screen name="login" />
            <Stack.Screen name="register" />
            <Stack.Screen name="forgot-password" />
            <Stack.Screen name="reset-password" />
            <Stack.Screen name="pending" />
            <Stack.Screen name="privacy" />
            {/* D76: cannot be swiped away; the only way out is a new password or signing out. */}
            <Stack.Screen name="change-password" options={{ gestureEnabled: false }} />
            <Stack.Screen name="second-step" />
            {/* L238.4: like D76, the only ways out are setting it up or signing out. */}
            <Stack.Screen name="enrol-second-step" options={{ gestureEnabled: false }} />
            <Stack.Screen name="(app)" />
          </Stack>
          <AppGate />
          </ToastProvider>
        </ThemeProvider>
        </ConfigProvider>
      </AuthProvider>
    </QueryClientProvider>
  );
}
