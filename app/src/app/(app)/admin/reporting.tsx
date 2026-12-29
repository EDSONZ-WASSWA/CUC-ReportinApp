/**
 * Reporting policies (L248.1, D33–D35): the rule in force for a cycle or one form, a change previewed before
 * it is saved, and who approved it. A change applies from the next period.
 */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Buttons, Heading, Line, useFailText } from '../../../features/accounts/parts';
import { useDesignForms } from '../../../features/builder/api';
import { ApprovalFields } from '../../../features/reporting/ApprovalFields';
import {
  approvalBody, approvalReady, CYCLES, draftOf, EMPTY_APPROVAL, inForce, pendingRows, policyBody, RULES, SEND_GATES, valueOf, WEEKDAYS,
  type Cycle, type Draft, type Policies, type PolicyRow, type Preview, type Rule, type Target,
} from '../../../features/reporting/model';
import { api, ApiError } from '../../../lib/api';
import { useConfDate } from '../../../lib/useConfDate';
import { Combobox } from '../../../ui/Combobox';
import { GlassCard } from '../../../ui/GlassCard';
import { InlineMessage } from '../../../ui/InlineMessage';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuCheckbox } from '../../../ui/NeuCheckbox';
import { NeuInput } from '../../../ui/NeuInput';
import { NeuSelect } from '../../../ui/NeuSelect';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { LoadNotice, SkeletonList } from '../../../ui/states';

export default function ReportingPolicies() {
  const { t } = useTranslation();
  const policies = useQuery({ queryKey: ['admin-reporting-policies'], queryFn: () => api<Policies>('admin/reporting-policies') });
  const forms = useDesignForms();
  const [scope, setScope] = useState<'cycle' | 'form'>('cycle');
  const [cycle, setCycle] = useState<Cycle>('monthly');
  const [formKey, setFormKey] = useState<string | null>(null);
  const [rule, setRule] = useState<Rule>('due_rule');
  const form = forms.data?.find((f) => f.key === formKey);
  const target: Target | null = scope === 'cycle' ? { scope, cycle } : form ? { scope, form: form.key, cycle: form.cycle } : null;

  return (
    <Screen>
      <PageHeader title={t('reporting.title')} description={t('reporting.hint')} />
      <LoadNotice of={policies} />
      <GlassCard style={styles.card}>
        <SegmentedControl options={[{ value: 'cycle', label: t('reporting.by_cycle') }, { value: 'form', label: t('reporting.one_form') }]} value={scope} onChange={(v) => setScope(v as 'cycle' | 'form')} />
        <View style={styles.pick}>
          {scope === 'cycle' ? (
            <NeuSelect label={t('reporting.cycle')} value={cycle} options={CYCLES.map((c) => ({ value: c, label: t(`reporting.cycles.${c}`) }))} onChange={(v) => setCycle(v as Cycle)} />
          ) : (
            <>
              <LoadNotice of={forms} />
              <Combobox label={t('reporting.form')} value={formKey} options={(forms.data ?? []).map((f) => ({ value: f.key, label: f.name }))} onChange={setFormKey} />
            </>
          )}
          <NeuSelect label={t('reporting.rule')} value={rule} options={RULES.map((r) => ({ value: r, label: t(`reporting.rules.${r}`) }))} onChange={(v) => setRule(v as Rule)} />
        </View>
      </GlassCard>
      {policies.isLoading ? <SkeletonList rows={3} /> : null}
      {policies.data && target ? (
        <Editor
          key={`${target.scope}-${target.scope === 'cycle' ? target.cycle : target.form}-${rule}`}
          policies={policies.data}
          target={target}
          rule={rule}
          names={new Map((forms.data ?? []).map((f) => [f.key, f.name]))}
          monthly={(forms.data ?? []).filter((f) => f.cycle === 'monthly').map((f) => f.key)}
        />
      ) : null}
    </Screen>
  );
}

function useRuleText(rule: Rule, names: Map<string, string>) {
  const { t } = useTranslation();
  return (value: unknown): string => {
    const d = draftOf(rule, value);
    if (rule === 'send_gate_monthly_forms') return d.forms.map((k) => names.get(k) ?? k).join(', ') || t('reporting.no_monthly_forms');
    if (rule === 'due_rule') return t('reporting.value_due', { count: Number(d.days) });
    if (rule === 'edit_window_hours') return t('reporting.value_hours', { count: Number(d.hours) });
    if (rule === 'send_gate') return t(`reporting.gates.${d.gate}`);
    if (!d.enabled) return t('reporting.reminders_off');
    const text = t('reporting.value_reminders', { start: d.start, every: d.every, after: d.after });
    return d.weekdays.length ? `${text} ${t('reporting.on_days', { days: d.weekdays.map((w) => t(`reporting.weekdays.${w}`)).join(', ') })}` : text;
  };
}

function Editor({ policies, target, rule, names, monthly }: { policies: Policies; target: Target; rule: Rule; names: Map<string, string>; monthly: string[] }) {
  const { t } = useTranslation();
  const date = useConfDate();
  const today = date.today();
  const qc = useQueryClient();
  const failText = useFailText();
  const text = useRuleText(rule, names);
  const current = inForce(policies, target, rule, today);
  const pending = pendingRows(policies, target, rule, today);
  const [draft, setDraft] = useState<Draft>(() => draftOf(rule, pending.at(-1)?.value ?? current.value));
  const [approval, setApproval] = useState(EMPTY_APPROVAL);
  const [preview, setPreview] = useState<Preview | null>(null);
  const [message, setMessage] = useState<{ ok: boolean; text: string } | null>(null);
  const [fields, setFields] = useState<Record<string, string[]>>({});
  const value = valueOf(rule, draft);
  const clear = () => { setMessage(null); setFields({}); };
  const set = (patch: Partial<Draft>) => { setDraft((d) => ({ ...d, ...patch })); setPreview(null); clear(); };
  const failed = (e: unknown) => {
    setFields(e instanceof ApiError ? e.fields ?? {} : {});
    setMessage({ ok: false, text: failText(e) });
  };
  const look = useMutation({ mutationFn: () => api<Preview>('admin/reporting-policies/preview', { method: 'POST', body: policyBody(target, rule, value) }) });
  const save = useMutation({
    mutationFn: () => api<{ policy: PolicyRow }>('admin/reporting-policies', { method: 'PUT', body: { ...policyBody(target, rule, value), approval: approvalBody(approval) } }),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ['admin-reporting-policies'] }),
  });
  const approved = (row: PolicyRow) =>
    row.approval ? t('reporting.approved_line', { by: row.approval.by, reference: row.approval.reference, date: date.day(row.approval.on, true) }) : null;
  const number = (key: 'days' | 'start' | 'every' | 'after' | 'hours', label: string) => (
    <NeuInput label={label} value={draft[key]} onChangeText={(v) => set({ [key]: v })} keyboardType="number-pad" />
  );

  return (
    <>
      <GlassCard style={styles.card}>
        <Heading>{t('reporting.in_force')}</Heading>
        <Line soft={false}>{text(current.value)}</Line>
        <Line>{t(`reporting.from.${current.from}`)}</Line>
        {current.row && approved(current.row) ? <Line>{approved(current.row)}</Line> : null}
        {pending.map((row) => (
          <View key={row.id} style={styles.pending}>
            <Line soft={false}>{t('reporting.from_date', { date: date.day(row.effective_from, true), value: text(row.value) })}</Line>
            {approved(row) ? <Line>{approved(row)}</Line> : null}
          </View>
        ))}
      </GlassCard>

      <GlassCard style={styles.card}>
        <Heading>{t('reporting.change')}</Heading>
        {rule === 'due_rule' ? number('days', t('reporting.days_after_end')) : null}
        {rule === 'edit_window_hours' ? number('hours', t('reporting.edit_window')) : null}
        {rule === 'send_gate' ? (
          <NeuSelect label={t('reporting.rules.send_gate')} value={draft.gate} options={SEND_GATES.map((g) => ({ value: g, label: t(`reporting.gates.${g}`) }))} onChange={(gate) => set({ gate })} />
        ) : null}
        {rule === 'send_gate_monthly_forms' ? (
          <>
            <Line>{t('reporting.monthly_forms_hint')}</Line>
            {[...new Set([...monthly, ...draft.forms])].map((k) => (
              <NeuCheckbox key={k} label={names.get(k) ?? k} value={draft.forms.includes(k)} onChange={(on) => set({ forms: on ? [...draft.forms, k] : draft.forms.filter((x) => x !== k) })} />
            ))}
          </>
        ) : null}
        {rule === 'reminders' ? (
          <>
            <NeuCheckbox label={t('reporting.reminders_on')} value={draft.enabled} onChange={(enabled) => set({ enabled })} />
            {number('start', t('reporting.start_before'))}
            {number('every', t('reporting.every'))}
            {number('after', t('reporting.continue_after'))}
            <Line>{t('reporting.weekdays_hint')}</Line>
            <View style={styles.days}>
              {WEEKDAYS.map((w) => (
                <NeuCheckbox key={w} label={t(`reporting.weekdays.${w}`)} value={draft.weekdays.includes(w)} onChange={(on) => set({ weekdays: on ? [...draft.weekdays, w] : draft.weekdays.filter((x) => x !== w) })} />
              ))}
            </View>
          </>
        ) : null}
        <Buttons>
          <NeuButton
            title={t('reporting.preview')}
            variant="secondary"
            loading={look.isPending}
            disabled={value === null}
            onPress={() => { clear(); look.mutateAsync().then(setPreview).catch(failed); }}
          />
        </Buttons>
        {preview ? (
          <View style={styles.preview}>
            <Line soft={false}>{t('reporting.applies_from', { date: date.day(preview.effective_from, true) })}</Line>
            {preview.periods.length > 0 ? <Line>{t('reporting.periods', { list: preview.periods.map((p) => p.label).join(', ') })}</Line> : null}
            <Line>{t('reporting.forms', { list: preview.forms.map((k) => names.get(k) ?? k).join(', ') || '—' })}</Line>
            <ApprovalFields value={approval} onChange={(a) => { setApproval(a); clear(); }} errors={fields} />
            <Buttons>
              <NeuButton
                title={t('reporting.save')}
                loading={save.isPending}
                disabled={value === null || !approvalReady(approval, today)}
                onPress={() => {
                  clear();
                  save.mutateAsync()
                    .then(() => { setPreview(null); setApproval(EMPTY_APPROVAL); setMessage({ ok: true, text: t('reporting.saved') }); })
                    .catch(failed);
                }}
              />
            </Buttons>
          </View>
        ) : null}
        {message ? <InlineMessage kind={message.ok ? 'ok' : 'error'}>{message.text}</InlineMessage> : null}
      </GlassCard>
    </>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12 },
  pick: { marginTop: 12 },
  pending: { marginTop: 8 },
  days: { flexDirection: 'row', flexWrap: 'wrap', columnGap: 16 },
  preview: { marginTop: 8 },
});
