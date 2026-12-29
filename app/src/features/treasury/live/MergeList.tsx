import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useAuth } from '../../../lib/auth';
import { useConfDate } from '../../../lib/useConfDate';
import { NeuButton } from '../../../ui/NeuButton';
import { useDecideMerge } from './api';
import { mayDecideMerges, type MergeProposal } from './model';
import { Line, Panel, ReasonDialog, useErrorText } from './parts';

/** Proposed merges of two names (D93): the treasurer proposes, the district pastor or an associate decides. */
export function MergeList({ merges }: { merges: readonly MergeProposal[] }) {
  return <View>{merges.map((m) => <MergeCard key={m.id} merge={m} />)}</View>;
}

function MergeCard({ merge: m }: { merge: MergeProposal }) {
  const { t } = useTranslation();
  const { user, can } = useAuth();
  const cd = useConfDate();
  const errorText = useErrorText();
  const decide = useDecideMerge();
  const [refusing, setRefusing] = useState(false);
  const decides = m.status === 'pending' && !!user && mayDecideMerges(user.roles, can);
  const mine = m.status === 'pending' && m.proposed_by?.id === user?.id;
  return (
    <Panel testID={`merge-${m.id}`}>
      <Line strong>{t('p11.merge.summary', { keep: m.keep?.name ?? '', merge: m.merge?.name ?? '' })}</Line>
      {m.note ? <Line>{m.note}</Line> : null}
      <Line soft>{t('p11.merge.proposed_by', { name: m.proposed_by?.name ?? '', date: cd.dateTime(m.proposed_at) })}</Line>
      {m.status !== 'pending' ? <Line soft>{t(`p11.merge.status_${m.status}`)}{m.decision_note ? `: ${m.decision_note}` : ''}</Line> : null}
      {decide.error && !refusing ? <Line>{errorText(decide.error)}</Line> : null}
      <View style={styles.actions}>
        {decides ? <NeuButton title={t('p11.merge.confirm')} size="sm" disabled={decide.isPending} onPress={() => decide.mutate({ id: m.id, action: 'confirm' })} /> : null}
        {decides ? <NeuButton title={t('p11.merge.refuse')} variant="secondary" size="sm" onPress={() => setRefusing(true)} /> : null}
        {mine ? <NeuButton title={t('p11.merge.withdraw')} variant="ghost" size="sm" disabled={decide.isPending} onPress={() => decide.mutate({ id: m.id, action: 'withdraw' })} /> : null}
      </View>
      <ReasonDialog
        visible={refusing}
        title={t('p11.merge.refuse')}
        label={t('p11.common.reason')}
        confirmTitle={t('p11.merge.refuse')}
        busy={decide.isPending}
        error={decide.error ? errorText(decide.error) : null}
        onConfirm={(note) => decide.mutate({ id: m.id, action: 'refuse', note }, { onSuccess: () => setRefusing(false) })}
        onClose={() => { setRefusing(false); decide.reset(); }}
      />
    </Panel>
  );
}

const styles = StyleSheet.create({ actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 10 } });
