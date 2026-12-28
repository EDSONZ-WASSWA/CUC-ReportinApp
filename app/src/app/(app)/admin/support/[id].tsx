/** One support issue, new or existing (L253): its state, its resolution and the account's security panel. */
import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Line, useFailText } from '../../../../features/accounts/parts';
import { SecuritySummary } from '../../../../features/accounts/SecuritySummary';
import { UserPicker } from '../../../../features/admin/UserPicker';
import { useIssue, useSaveIssue } from '../../../../features/support/api';
import { CATEGORIES, draftOf, draftReady, issueBody, needsResolution, STATUSES, type Category, type Draft, type Issue, type Status } from '../../../../features/support/model';
import { useAuth } from '../../../../lib/auth';
import { useConfDate } from '../../../../lib/useConfDate';
import { GlassCard } from '../../../../ui/GlassCard';
import { InlineMessage } from '../../../../ui/InlineMessage';
import { NeuButton } from '../../../../ui/NeuButton';
import { NeuInput } from '../../../../ui/NeuInput';
import { NeuSelect } from '../../../../ui/NeuSelect';
import { PageHeader } from '../../../../ui/PageHeader';
import { Screen, useBreakpoint } from '../../../../ui/Screen';
import { LoadNotice, SkeletonList } from '../../../../ui/states';

export default function SupportIssue() {
  const { t } = useTranslation();
  const params = useLocalSearchParams<{ id: string; category?: string; saved?: string }>();
  const id = params.id === 'new' ? null : Number(params.id);
  const issue = useIssue(id !== null && Number.isFinite(id) ? id : null);

  if (id !== null && !issue.data) {
    return (
      <Screen>
        <PageHeader title={t('support.issue')} />
        <LoadNotice of={issue} />
        {issue.isLoading ? <SkeletonList rows={5} /> : null}
      </Screen>
    );
  }
  return <Form key={id ?? 'new'} issue={issue.data ?? null} category={params.category} created={params.saved === '1'} />;
}

function Form({ issue, category, created }: { issue: Issue | null; category?: string; created: boolean }) {
  const { t } = useTranslation();
  const { can } = useAuth();
  const date = useConfDate();
  const failText = useFailText();
  const wide = useBreakpoint().desktop;
  const [draft, setDraft] = useState<Draft>(() => draftOf(issue, category));
  const [saved, setSaved] = useState(created);
  const save = useSaveIssue(issue?.id ?? null);
  const set = (patch: Partial<Draft>) => { setDraft((d) => ({ ...d, ...patch })); setSaved(false); save.reset(); };
  const account = draft.account && can('users.manage') ? draft.account : null;

  const submit = () => {
    setSaved(false);
    save.mutate(issueBody(draft, issue !== null), {
      onSuccess: (answer) => {
        if (issue === null) router.replace(`/(app)/admin/support/${answer.issue.id}?saved=1`);
        else setSaved(true);
      },
    });
  };

  return (
    <Screen>
      <PageHeader title={issue ? issue.title : t('support.new')} />
      <View style={wide && account ? styles.two : undefined}>
        <View style={wide && account ? styles.main : undefined}>
          <GlassCard style={styles.card}>
            <InlineMessage kind="error">{t('support.no_figures')}</InlineMessage>
            <NeuInput label={t('support.title_label')} value={draft.title} onChangeText={(title) => set({ title })} maxLength={200} />
            <NeuSelect label={t('support.category_label')} value={draft.category} options={CATEGORIES.map((c) => ({ value: c, label: t(`support.category.${c}`) }))} onChange={(c) => set({ category: c as Category })} />
            <NeuInput label={t('support.description')} variant="multiline" value={draft.description} onChangeText={(description) => set({ description })} maxLength={5000} />
            <UserPicker label={t('support.reporter_account')} value={draft.reporter} onChange={(reporter) => set({ reporter })} status={null} />
            {draft.reporter ? null : <NeuInput label={t('support.reporter_name')} value={draft.reporterName} onChangeText={(reporterName) => set({ reporterName })} maxLength={120} />}
            <UserPicker label={t('support.account')} value={draft.account} onChange={(next) => set({ account: next })} status={null} />
            <NeuInput label={t('support.reference')} value={draft.reference} onChangeText={(reference) => set({ reference })} maxLength={60} autoCapitalize="characters" autoCorrect={false} />
            {issue ? (
              <>
                <NeuSelect label={t('support.state')} value={draft.status} options={STATUSES.map((s) => ({ value: s, label: t(`support.status.${s}`) }))} onChange={(s) => set({ status: s as Status })} />
                {draft.status === 'escalated' ? <Line>{t('support.escalate_hint')}</Line> : null}
                <NeuInput
                  label={t('support.resolution')}
                  variant="multiline"
                  value={draft.resolution}
                  onChangeText={(resolution) => set({ resolution })}
                  maxLength={5000}
                  error={needsResolution(draft) ? t('support.resolution_required') : undefined}
                />
              </>
            ) : null}
            {save.error ? <InlineMessage kind="error">{failText(save.error)}</InlineMessage> : null}
            {saved ? <InlineMessage kind="ok">{t('common.saved')}</InlineMessage> : null}
            <NeuButton title={issue ? t('common.save') : t('support.create')} loading={save.isPending} disabled={!draftReady(draft)} onPress={submit} />
          </GlassCard>
          {issue ? (
            <GlassCard style={styles.card}>
              <Line>{t('support.opened', { date: date.dateTime(issue.created_at), name: issue.created_by?.name ?? '—' })}</Line>
              {issue.escalated_at ? <Line>{t('support.escalated_on', { date: date.dateTime(issue.escalated_at) })}</Line> : null}
              {issue.resolved_at ? <Line>{t('support.resolved_on', { date: date.dateTime(issue.resolved_at), name: issue.resolved_by?.name ?? '—' })}</Line> : null}
            </GlassCard>
          ) : null}
        </View>
        {account ? <View style={wide ? styles.side : undefined}><SecuritySummary key={account.id} id={account.id} name={account.name} /></View> : null}
      </View>
    </Screen>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12 },
  two: { flexDirection: 'row', gap: 16, alignItems: 'flex-start' },
  main: { flex: 1, minWidth: 0 },
  side: { width: 360 },
});
