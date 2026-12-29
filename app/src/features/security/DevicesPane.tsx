import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useConfig } from '../../lib/ConfigProvider';
import { formatDateTime } from '../../lib/format';
import { useTheme } from '../../lib/theme';
import { InlineMessage } from '../../ui/InlineMessage';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { StatusPill } from '../../ui/StatusBadge';
import { ErrorState, SkeletonBlock } from '../../ui/states';
import { useSessions, useSignOutDevices, type Session } from './api';
import { withReference } from '../../lib/requestRef';

/** Profile › Security: where the account is signed in (L239.3). This device is signed out with "Sign out". */
export function DevicesPane() {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const { config } = useConfig();
  const sessions = useSessions();
  const signOut = useSignOutDevices();
  const [asked, setAsked] = useState<Session | 'others' | null>(null);
  const list = sessions.data;
  const when = (iso: string | null) => formatDateTime(iso, i18n.language, config.signed_in?.calendar.timezone);
  const name = (s: Session) => s.label || t(`devices.client_${s.client}`);
  const others = (list ?? []).filter((s) => !s.current);

  const confirm = () => {
    const target = asked;
    setAsked(null);
    if (target) signOut.mutate(target === 'others' ? 'others' : target.id);
  };

  return (
    <View>
      <Text accessibilityRole="header" style={[styles.label, { color: theme.text }]}>{t('devices.title')}</Text>
      <Text style={[styles.meta, { color: theme.textSoft }]}>{t('devices.hint')}</Text>
      {sessions.isPending ? <SkeletonBlock lines={3} /> : null}
      {sessions.isError && !list ? <ErrorState message={withReference(t('devices.load_failed'), sessions.error)} onRetry={() => void sessions.refetch()} /> : null}
      {(list ?? []).map((s) => (
        <View key={s.id} style={[styles.item, { borderBottomColor: theme.border }]}>
          <View style={styles.text}>
            <Text style={[styles.name, { color: theme.text }]}>{name(s)}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]}>
              {[t(`devices.client_${s.client}`), s.ip_hint, t('devices.last_used', { date: when(s.last_used_at ?? s.created_at) })].filter(Boolean).join(' · ')}
            </Text>
          </View>
          {s.current ? (
            <StatusPill tone="submitted" label={t('devices.this_device')} />
          ) : (
            <NeuButton title={t('common.sign_out')} variant="secondary" size="sm" accessibilityLabel={t('devices.sign_out_named', { name: name(s) })} onPress={() => setAsked(s)} />
          )}
        </View>
      ))}
      {signOut.isError ? <InlineMessage kind="error">{signOut.error.message}</InlineMessage> : null}
      {others.length > 0 ? <NeuButton title={t('devices.sign_out_others')} variant="secondary" loading={signOut.isPending} onPress={() => setAsked('others')} /> : null}

      <Modal visible={asked !== null} title={t('devices.confirm_title')} onClose={() => setAsked(null)}>
        <Text style={[styles.meta, { color: theme.text, marginBottom: 12 }]}>
          {asked === 'others' ? t('devices.confirm_others') : asked ? t('devices.confirm_one', { name: name(asked) }) : ''}
        </Text>
        <View style={styles.row}>
          <NeuButton title={t('common.sign_out')} variant="danger" onPress={confirm} />
          <NeuButton title={t('common.cancel')} variant="secondary" onPress={() => setAsked(null)} />
        </View>
      </Modal>
    </View>
  );
}

const styles = StyleSheet.create({
  label: { fontFamily: Fonts.bodySemi, fontSize: FontSize.base },
  item: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: 8, paddingVertical: 10, borderBottomWidth: 1 },
  text: { flexGrow: 1, flexShrink: 1, flexBasis: 200 },
  name: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm },
  meta: { fontFamily: Fonts.body, fontSize: FontSize.xs, lineHeight: 18, marginTop: 2 },
  row: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
});
