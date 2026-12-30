import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { ApiError } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { mayOpen } from '../../../lib/adminAccess';
import { useConfDate } from '../../../lib/useConfDate';
import { useChurches } from '../../churches/api';
import { NeuButton } from '../../../ui/NeuButton';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { EmptyState, LoadNotice, SkeletonBlock } from '../../../ui/states';
import {
  useApproveTreasurer, useDecideLocalFund, useFindings, useLocalFunds, useMerges, useRefuseTreasurer, useTreasurerRegistrations,
  type TreasurerRegistration,
} from './api';
import { FindingsList } from './FindingsList';
import { AnalysisButton } from './AnalysisButton';
import { MergeList } from './MergeList';
import { mayDecideMerges, type LocalFund } from './model';
import { Line, Panel, ReasonDialog, useErrorText, NoAccess } from './parts';

/**
 * The district pastorate's "Treasurer approvals" (L301, D37): registrations of treasurers and assistants, and the
 * other treasury matters that wait for them (merges of names, a church's own funds, audit findings).
 */
export function ApprovalsScreen() {
  const { user, can } = useAuth();
  const { t } = useTranslation();
  const list = useTreasurerRegistrations(can('treasurers.approve'));
  const decides = !!user && mayDecideMerges(user.roles, can);
  const merges = useMerges({ status: 'pending' }, decides);
  const findings = useFindings({}, can('audit.findings.confirm'));
  const churches = useChurches(undefined, { enabled: can('reports.sign_off') });
  if (!mayOpen('/treasurer-approvals', can)) return <NoAccess />;

  const rows = list.data ?? [];
  const waiting = (findings.data ?? []).filter((f) => f.status === 'accepted' || f.status === 'disputed');
  return (
    <Screen>
      <PageHeader title={t('p11.approvals.title')} description={t('p11.approvals.subtitle')} actions={<AnalysisButton />} />
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonBlock lines={4} /> : null}
      {!list.isLoading && !list.error && rows.length === 0 ? <EmptyState title={t('p11.approvals.empty_title')} hint={t('p11.approvals.empty_hint')} /> : null}
      {rows.map((r) => <Registration key={r.id} row={r} />)}

      {decides && (merges.data ?? []).length > 0 ? (
        <View>
          <Heading>{t('p11.merge.title')}</Heading>
          <MergeList merges={merges.data ?? []} />
        </View>
      ) : null}

      {can('reports.sign_off') ? (churches.data ?? []).map((c) => <PendingFunds key={c.id} church={c} />) : null}

      {waiting.length > 0 ? (
        <View>
          <Heading>{t('p11.findings.to_confirm')}</Heading>
          <FindingsList findings={waiting} openReport />
        </View>
      ) : null}
    </Screen>
  );
}

function Heading({ children }: { children: string }) {
  return <Line strong style={styles.heading}>{children}</Line>;
}

function Registration({ row }: { row: TreasurerRegistration }) {
  const { t } = useTranslation();
  const cd = useConfDate();
  const errorText = useErrorText();
  const approve = useApproveTreasurer();
  const refuse = useRefuseTreasurer();
  const [refusing, setRefusing] = useState(false);
  const taken = approve.error instanceof ApiError && approve.error.code === 'treasurer_seat_taken'
    ? (approve.error.details as { holder?: { name?: string } } | undefined)?.holder?.name ?? ''
    : null;
  return (
    <Panel title={row.name} testID={`registration-${row.id}`}>
      <Line strong>{t(`p11.approvals.position_${row.position}`)} · {row.church?.name}</Line>
      <Line soft>{[row.phone, row.email].filter(Boolean).join(' · ')}</Line>
      <Line soft>{t('p11.approvals.requested', { date: cd.dateTime(row.requested_at) })}</Line>
      {approve.error ? <Line style={styles.error}>{taken !== null ? t('p11.approvals.seat_taken', { name: taken }) : errorText(approve.error)}</Line> : null}
      <View style={styles.actions}>
        <NeuButton title={t('p11.approvals.approve')} size="sm" loading={approve.isPending} onPress={() => approve.mutate(row.id)} />
        <NeuButton title={t('p11.approvals.refuse')} variant="secondary" size="sm" onPress={() => setRefusing(true)} />
      </View>
      <ReasonDialog
        visible={refusing}
        title={t('p11.approvals.refuse_title', { name: row.name })}
        label={t('p11.common.reason')}
        confirmTitle={t('p11.approvals.refuse')}
        busy={refuse.isPending}
        error={refuse.error ? errorText(refuse.error) : null}
        onConfirm={(reason) => refuse.mutate({ id: row.id, reason }, { onSuccess: () => setRefusing(false) })}
        onClose={() => { setRefusing(false); refuse.reset(); }}
      />
    </Panel>
  );
}

/** A church's own local funds waiting for the pastor (L304.2); nothing is drawn when none waits. */
function PendingFunds({ church }: { church: { id: number; name: string } }) {
  const { t } = useTranslation();
  const funds = useLocalFunds(church.id);
  const pending = (funds.data?.data ?? []).filter((f) => f.status === 'pending');
  if (pending.length === 0) return null;
  return (
    <Panel title={t('p11.funds.waiting', { church: church.name })}>
      {pending.map((f) => <FundRow key={f.id} fund={f} />)}
    </Panel>
  );
}

function FundRow({ fund }: { fund: LocalFund }) {
  const { t } = useTranslation();
  const errorText = useErrorText();
  const decide = useDecideLocalFund();
  const [refusing, setRefusing] = useState(false);
  return (
    <View style={styles.fund}>
      <Line strong>{fund.label}</Line>
      <Line soft>{fund.proposed_by?.name}</Line>
      {decide.error ? <Line style={styles.error}>{errorText(decide.error)}</Line> : null}
      <View style={styles.actions}>
        <NeuButton title={t('p11.approvals.approve')} size="sm" disabled={decide.isPending} onPress={() => decide.mutate({ id: fund.id, action: 'approve' })} />
        <NeuButton title={t('p11.approvals.refuse')} variant="secondary" size="sm" onPress={() => setRefusing(true)} />
      </View>
      <ReasonDialog
        visible={refusing}
        title={fund.label}
        label={t('p11.common.reason')}
        confirmTitle={t('p11.approvals.refuse')}
        busy={decide.isPending}
        onConfirm={(note) => decide.mutate({ id: fund.id, action: 'refuse', note }, { onSuccess: () => setRefusing(false) })}
        onClose={() => setRefusing(false)}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  heading: { marginTop: 16, marginBottom: 8 },
  actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 10 },
  error: { marginTop: 6 },
  fund: { marginTop: 8 },
});
