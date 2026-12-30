import { Redirect, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useDecide, useIntervention, useInterventions, useViews, type Decision } from '../../features/interventions/api';
import { DEFAULT_HOURS, grantHours, stateOf, type Intervention } from '../../features/interventions/model';
import { RequestItem } from '../../features/interventions/RequestItem';
import { useNow } from '../../features/interventions/useNow';
import { useInterventionText } from '../../features/interventions/useText';
import { mayOpen } from '../../lib/adminAccess';
import { useAuth } from '../../lib/auth';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { InlineMessage } from '../../ui/InlineMessage';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { NeuInput } from '../../ui/NeuInput';
import { PageHeader } from '../../ui/PageHeader';
import { Screen } from '../../ui/Screen';
import { EmptyState, ErrorState, SkeletonList } from '../../ui/states';
import { withReference } from '../../lib/requestRef';

type Asked = { action: 'approve' | 'refuse' | 'revoke' | 'views'; item: Intervention };

/**
 * The recipients' side of technical access (L245.4): requests to see a report their department or office
 * receives. Outside the console, because directors and officers never enter it.
 */
export default function AccessRequestsScreen() {
  const { can } = useAuth();
  if (!mayOpen('/access-requests', can)) return <Redirect href="/(app)/dashboard" />;
  return <AccessRequests />;
}

function AccessRequests() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const now = useNow();
  const { id } = useLocalSearchParams<{ id?: string }>();
  const openId = Number(id) || null;
  const linked = useIntervention(openId);
  const waiting = useInterventions({ scope: 'to_decide', status: 'pending' });
  const live = useInterventions({ scope: 'to_decide', status: 'approved' });
  const history = useInterventions({ scope: 'to_decide' });
  const [asked, setAsked] = useState<Asked | null>(null);

  const rows = (q: typeof waiting) => (q.data?.pages ?? []).flatMap((p) => p.data).filter((i) => i.id !== openId);
  const waitingRows = rows(waiting).filter((i) => stateOf(i, now) === 'waiting');
  const liveRows = rows(live).filter((i) => stateOf(i, now) === 'live');
  const pastRows = rows(history).filter((i) => !['waiting', 'live'].includes(stateOf(i, now)));

  const actions = (item: Intervention) => (
    <>
      {item.can?.approve ? <NeuButton title={t('access.approve')} onPress={() => setAsked({ action: 'approve', item })} /> : null}
      {item.can?.refuse ? <NeuButton title={t('access.refuse')} variant="secondary" onPress={() => setAsked({ action: 'refuse', item })} /> : null}
      {item.can?.revoke && stateOf(item, now) === 'live' ? <NeuButton title={t('access.revoke')} variant="danger" onPress={() => setAsked({ action: 'revoke', item })} /> : null}
      {(item.views?.count ?? 0) > 0 ? <NeuButton title={t('access.see_views')} variant="ghost" onPress={() => setAsked({ action: 'views', item })} /> : null}
    </>
  );
  const item = (i: Intervention, highlight?: boolean) => (
    <RequestItem key={i.id} item={i} now={now} showRequester highlight={highlight}>{actions(i)}</RequestItem>
  );
  const heading = (key: string) => <Text accessibilityRole="header" style={[styles.heading, { color: theme.text }]}>{t(key)}</Text>;

  const failed = waiting.isError && !waiting.data;
  return (
    <Screen>
      <PageHeader title={t('access.requests_title')} description={t('access.requests_hint')} />
      {linked.data ? item(linked.data, true) : null}
      {linked.isError ? <InlineMessage kind="error">{t('access.not_found')}</InlineMessage> : null}
      {failed ? <ErrorState message={withReference(t('access.load_failed'), waiting.error ?? live.error ?? history.error)} onRetry={() => { void waiting.refetch(); void live.refetch(); void history.refetch(); }} /> : null}
      {waiting.isPending ? <SkeletonList rows={3} /> : null}
      {waiting.data ? (
        <>
          {heading('access.section_waiting')}
          {waitingRows.length ? waitingRows.map((i) => item(i)) : <EmptyState title={t('access.none_waiting')} />}
          {waiting.hasNextPage ? <NeuButton title={t('access.more')} variant="ghost" onPress={() => void waiting.fetchNextPage()} /> : null}
          {liveRows.length ? heading('access.section_live') : null}
          {liveRows.map((i) => item(i))}
          {live.hasNextPage ? <NeuButton title={t('access.more')} variant="ghost" onPress={() => void live.fetchNextPage()} /> : null}
          {pastRows.length ? heading('access.section_past') : null}
          {pastRows.map((i) => item(i))}
          {history.hasNextPage ? <NeuButton title={t('access.more')} variant="ghost" onPress={() => void history.fetchNextPage()} /> : null}
        </>
      ) : null}
      {asked?.action === 'views' ? <ViewsDialog item={asked.item} onClose={() => setAsked(null)} /> : null}
      {asked && asked.action !== 'views' ? <DecideDialog action={asked.action} item={asked.item} onClose={() => setAsked(null)} /> : null}
    </Screen>
  );
}

function DecideDialog({ action, item, onClose }: { action: 'approve' | 'refuse' | 'revoke'; item: Intervention; onClose: () => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { refusal } = useInterventionText();
  const decide = useDecide();
  const [hours, setHours] = useState(String(DEFAULT_HOURS));
  const [note, setNote] = useState('');
  const chosen = grantHours(hours);
  const ready = action === 'approve' ? chosen !== null : action === 'refuse' ? note.trim() !== '' : true;

  const submit = () => {
    if (!ready || decide.isPending) return;
    const body: Decision = action === 'approve' ? { id: item.id, action, hours: chosen! }
      : action === 'refuse' ? { id: item.id, action, note: note.trim() }
        : { id: item.id, action };
    decide.mutate(body, { onSuccess: onClose });
  };

  return (
    <Modal visible title={t(`access.dialog_${action}`)} onClose={onClose}>
      <Text style={[styles.body, { color: theme.text }]}>{t(`access.${action}_body`, { name: item.requester?.name ?? '' })}</Text>
      {action === 'approve' ? (
        <NeuInput label={t('access.hours')} variant="number" value={hours} onChangeText={setHours} hint={t('access.hours_hint')} error={chosen === null ? t('access.hours_hint') : undefined} onSubmitEditing={submit} />
      ) : null}
      {action === 'refuse' ? <NeuInput label={t('access.note')} variant="multiline" maxLength={500} value={note} onChangeText={setNote} /> : null}
      {decide.isError ? <InlineMessage kind="error">{refusal(decide.error)}</InlineMessage> : null}
      <View style={styles.row}>
        <NeuButton title={t(`access.${action}`)} variant={action === 'approve' ? 'primary' : 'danger'} disabled={!ready} loading={decide.isPending} onPress={submit} />
        <NeuButton title={t('common.cancel')} variant="secondary" onPress={onClose} />
      </View>
    </Modal>
  );
}

function ViewsDialog({ item, onClose }: { item: Intervention; onClose: () => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { dateTime } = useConfDate();
  const views = useViews(item.id);
  return (
    <Modal visible title={t('access.views_title')} onClose={onClose}>
      {views.isPending ? <SkeletonList rows={2} /> : null}
      {views.isError ? <InlineMessage kind="error">{withReference(t('access.load_failed'), views.error)}</InlineMessage> : null}
      {(views.data ?? []).map((v, i) => (
        <Text key={i} style={[styles.body, { color: theme.text }]}>{[dateTime(v.at), v.by?.name, t(`access.format_${v.format}`)].filter(Boolean).join(' · ')}</Text>
      ))}
      <NeuButton title={t('common.close')} variant="secondary" onPress={onClose} />
    </Modal>
  );
}

const styles = StyleSheet.create({
  heading: { fontFamily: Fonts.heading, fontSize: FontSize.base, marginTop: 8, marginBottom: 8 },
  body: { fontFamily: Fonts.body, fontSize: FontSize.sm, lineHeight: 20, marginBottom: 12 },
  row: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
});
