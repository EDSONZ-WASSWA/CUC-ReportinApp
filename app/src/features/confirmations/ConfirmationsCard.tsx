/** L265.2: on the officers' Home and in Staff while a seat or a delegation waits for the officer. */
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { ApiError } from '../../lib/api';
import { useAuth } from '../../lib/auth';
import { OFFICERS } from '../../lib/nav';
import { useConfDate } from '../../lib/useConfDate';
import { GlassCard } from '../../ui/GlassCard';
import { InlineMessage } from '../../ui/InlineMessage';
import { NeuButton } from '../../ui/NeuButton';
import { Buttons, ConfirmDialog, Heading, Line, useFailText, type Ask } from '../accounts/parts';
import { useAnswerConfirmation, useConfirmations } from './api';
import { ANSWER_ERRORS, permissionKey, type Answer, type Confirmation } from './model';

export function ConfirmationsCard() {
  const { t } = useTranslation();
  const { user } = useAuth();
  const date = useConfDate();
  const list = useConfirmations(!!user?.roles.some((r) => OFFICERS.includes(r)));
  const answer = useAnswerConfirmation();
  const failText = useFailText();
  const [ask, setAsk] = useState<Ask | null>(null);
  const [message, setMessage] = useState<{ kind: 'ok' | 'error'; text: string } | null>(null);
  const rows = list.data ?? [];
  if (rows.length === 0 && !message) return null;

  const name = (c: Confirmation) => c.holder?.name ?? '—';
  const what = (c: Confirmation): string => {
    if (c.kind === 'assistant_seat') return t('confirmations.seat', { name: name(c) });
    return t('confirmations.delegation', {
      name: name(c),
      district: c.delegation?.district?.name ?? '—',
      form: c.delegation?.form?.display_name ?? t('admin.all_forms'),
    });
  };

  const send = (item: Confirmation, choice: Answer) => {
    setMessage(null);
    answer.mutateAsync({ item, answer: choice })
      .then(() => setMessage({ kind: 'ok', text: t(`confirmations.done_${choice}`, { name: name(item) }) }))
      .catch((e) => setMessage({
        kind: 'error',
        text: e instanceof ApiError && ANSWER_ERRORS.includes(e.code) ? t(`confirmations.error.${e.code}`) : failText(e),
      }));
  };

  const confirm = (item: Confirmation, choice: Answer) => setAsk({
    title: t(`confirmations.${choice}_title`),
    body: `${what(item)} ${t(`confirmations.${choice}_body`)}`,
    action: t(`confirmations.${choice}`),
    danger: choice === 'decline',
    run: () => send(item, choice),
  });

  return (
    <GlassCard style={styles.card}>
      <Heading>{t('confirmations.title')}</Heading>
      {message ? <InlineMessage kind={message.kind}>{message.text}</InlineMessage> : null}
      {rows.map((c) => (
        <View key={`${c.kind}-${c.id}`} style={styles.item}>
          <Line soft={false}>{what(c)}</Line>
          {c.seat ? <Line>{c.seat.permissions.map((p) => t(`confirmations.permission.${permissionKey(p)}`, p)).join(', ')}</Line> : null}
          {c.delegation?.expires_on ? <Line>{t('confirmations.until', { date: date.day(c.delegation.expires_on, true) })}</Line> : null}
          <Line>
            {[
              c.prepared_by ? t('confirmations.prepared_by', { name: c.prepared_by.name }) : null,
              c.lapses_at ? t('confirmations.lapses', { date: date.dateTime(c.lapses_at) }) : null,
            ].filter(Boolean).join(' · ')}
          </Line>
          <Buttons>
            <NeuButton title={t('confirmations.confirm')} disabled={answer.isPending} onPress={() => confirm(c, 'confirm')} />
            <NeuButton title={t('confirmations.decline')} variant="secondary" disabled={answer.isPending} onPress={() => confirm(c, 'decline')} />
          </Buttons>
        </View>
      ))}
      <ConfirmDialog ask={ask} onClose={() => setAsk(null)} />
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 16 },
  item: { marginTop: 8 },
});
