/** The account's security panel beside a support issue about it (L253.3, L246.6), read only. */
import { router } from 'expo-router';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useConfDate } from '../../lib/useConfDate';
import { GlassCard } from '../../ui/GlassCard';
import { NeuButton } from '../../ui/NeuButton';
import { LoadNotice, SkeletonList } from '../../ui/states';
import { useSecurity } from './api';
import { secondStepState } from './model';
import { Buttons, Heading, Line } from './parts';

export function SecuritySummary({ id, name }: { id: number; name: string }) {
  const { t } = useTranslation();
  const date = useConfDate();
  const query = useSecurity(id);
  const security = query.data;
  return (
    <GlassCard style={styles.card}>
      <Heading>{t('support.account_security', { name })}</Heading>
      <LoadNotice of={query} />
      {!security ? (query.isLoading ? <SkeletonList rows={3} /> : null) : (
        <>
          <Line soft={false}>{t(`accounts.second_step_state.${secondStepState(security.second_step) ?? 'off'}`)}</Line>
          <Line soft={!security.lockout.locked}>
            {security.lockout.locked && security.lockout.until ? t('accounts.locked_until', { date: date.dateTime(security.lockout.until) }) : t('accounts.not_locked')}
          </Line>
          <View style={styles.block}>
            <Heading>{t('accounts.devices')}</Heading>
            {security.sessions.length === 0 ? <Line>{t('accounts.no_devices')}</Line> : null}
            {security.sessions.map((s) => (
              <Line key={s.id}>{[s.label ?? t(`accounts.client.${s.client}`, s.client), s.ip_hint, s.last_used_at ? t('accounts.last_used', { date: date.dateTime(s.last_used_at) }) : null].filter(Boolean).join(' · ')}</Line>
            ))}
          </View>
          <View style={styles.block}>
            <Heading>{t('accounts.sign_ins')}</Heading>
            {security.recent_sign_ins.length === 0 ? <Line>{t('accounts.no_sign_ins')}</Line> : null}
            {security.recent_sign_ins.map((e, i) => (
              <Line key={`${e.at}-${i}`} soft={e.result === 'success'}>
                {[date.dateTime(e.at), t(`accounts.result.${e.result}`, e.result), e.label, e.ip_hint, e.new_device ? t('accounts.new_device') : null].filter(Boolean).join(' · ')}
              </Line>
            ))}
          </View>
        </>
      )}
      <Buttons><NeuButton title={t('support.open_account')} variant="secondary" onPress={() => router.push(`/(app)/admin/users/${id}`)} /></Buttons>
    </GlassCard>
  );
}

const styles = StyleSheet.create({ card: { marginBottom: 12 }, block: { marginTop: 12 } });
