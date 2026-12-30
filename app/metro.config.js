// L270.1: Sentry's Metro configuration (Expo's default plus a debug id per bundle, which matches its source map).
// https://docs.sentry.io/platforms/react-native/guides/expo/
const { getSentryExpoConfig } = require('@sentry/react-native/metro');

module.exports = getSentryExpoConfig(__dirname);
