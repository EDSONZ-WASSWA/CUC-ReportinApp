/**
 * The publish dialog (D45, L141, L146): who approved, the owner's choice for the current period and what
 * it does to open drafts, returned and sent reports. The choice is the owner's, so it is shown, not
 * offered: the IT admin only publishes what the owner approved.
 */
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../../constants/theme';
import { useDay } from '../../hooks/use-day';
import { useTheme } from '../../lib/theme';
import { useConfDate } from '../../lib/useConfDate';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { InlineMessage } from '../../ui/InlineMessage';
import { SkeletonBlock } from '../../ui/states';
import { ApprovalFields } from '../reporting/ApprovalFields';
import { approvalBody, approvalReady, EMPTY_APPROVAL, type Approval as PolicyApproval } from '../reporting/model';
import { useImpact, type Approval } from './api';
import { ImpactSummaryView } from './ImpactSummary';
import { withReference } from '../../lib/requestRef';

type Props = {
  visible: boolean;
  onClose: () => void;
  formKey: string;
  version: number | null;
  approval: Approval | null;
  busy: boolean;
  onPublish: (policy?: PolicyApproval) => void;
};

export function PublishDialog({ visible, onClose, formKey, version, approval, busy, onPublish }: Props) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const day = useDay();
  const impact = useImpact(formKey, visible, version ?? undefined);
  const current = approval?.applies_to_current_period ?? false;
  const confDate = useConfDate();
  // L265.1: who approved the change of the due date, asked only when this version changes it.
  const [policy, setPolicy] = useState<PolicyApproval>(EMPTY_APPROVAL);
  const rule = impact.data?.due_rule_changes ? impact.data.due_rule : null;
  const needsPolicy = !!impact.data?.due_rule_changes;
  const policyReady = !needsPolicy || approvalReady(policy, confDate.today());
  return (
    <Modal visible={visible} onClose={onClose} title={t('admin.publish_draft')}>
      <View>
        {approval ? (
          <Text style={[styles.line, { color: theme.text }]}>
            {t('builder.publish.approved_by', { unit: approval.unit.name, name: approval.decided_by.name, date: day(approval.decided_at) })}
          </Text>
        ) : (
          <InlineMessage kind="error">{t('builder.err.not_approved')}</InlineMessage>
        )}
        {approval?.note ? <Text style={[styles.note, { color: theme.textSoft }]}>{t('builder.publish.note', { note: approval.note })}</Text> : null}
        <Text style={[styles.head, { color: theme.text }]}>{t('builder.publish.what_happens')}</Text>
        {impact.isLoading ? <SkeletonBlock lines={3} /> : null}
        {impact.isError ? <InlineMessage kind="error">{withReference(t('builder.publish.impact_failed'), impact.error)}</InlineMessage> : null}
        {impact.data ? (
          <>
            <Text style={[styles.hint, { color: theme.textSoft }]}>
              {impact.data.first_version ? '' : current ? t('builder.publish.owner_chose_current') : t('builder.publish.owner_chose_next')}
            </Text>
            <ImpactSummaryView impact={impact.data} appliesToCurrentPeriod={current} />
          </>
        ) : null}
        <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.publish.never_deleted')}</Text>
        {needsPolicy ? (
          <>
            {rule ? (
              <Text style={[styles.line, { color: theme.warnText }]}>
                {t('builder.publish.due_changes', { from: rule.in_force?.days ?? '—', to: rule.version.days })}
                {/* 2000-01-01: a form with no reports, so there is no date it starts from. */}
                {rule.effective_from > '2000-01-01' ? ` ${t('builder.publish.due_from', { date: day(rule.effective_from) })}` : ''}
              </Text>
            ) : null}
            <ApprovalFields value={policy} onChange={setPolicy} />
          </>
        ) : null}
        <View style={styles.buttons}>
          <NeuButton title={t('common.publish')} onPress={() => onPublish(needsPolicy ? approvalBody(policy) : undefined)} loading={busy} disabled={!approval || impact.isLoading || !policyReady} />
          <NeuButton title={t('common.cancel')} variant="secondary" onPress={onClose} />
        </View>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  line: { fontSize: FontSize.sm, fontWeight: '700', marginBottom: 4 },
  note: { fontSize: FontSize.sm, marginBottom: 6 },
  head: { fontSize: FontSize.base, fontWeight: '800', marginTop: 10 },
  hint: { fontSize: FontSize.sm, marginVertical: 6 },
  buttons: { flexDirection: 'row', gap: 8, marginTop: 12, flexWrap: 'wrap' },
});
