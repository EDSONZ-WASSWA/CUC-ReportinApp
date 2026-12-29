/**
 * The form builder (docs/p5/DESIGN.md 4.1): the Build tab is three panes (palette and outline, canvas,
 * property panel), with Preview, Settings, Checks and JSON beside it. Editing needs a desktop width
 * (1024 px or more, L153); below that the same screen is read-only: the outline and the previews.
 */
import { useCallback, useMemo, useRef, useState } from 'react';
import { ScrollView, StyleSheet, Text, useWindowDimensions, View, type HostInstance, type ScrollViewInstance } from 'react-native';
import { useTranslation } from 'react-i18next';
import { useQueryClient } from '@tanstack/react-query';

import { FontSize } from '../../constants/theme';
import { ApiError } from '../../lib/api';
import { useTheme } from '../../lib/theme';
import { useDepartments } from '../admin/api';
import { GlassCard } from '../../ui/GlassCard';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { NeuInput } from '../../ui/NeuInput';
import { NeuSelect } from '../../ui/NeuSelect';
import { Screen } from '../../ui/Screen';
import { useToast } from '../../ui/ToastProvider';
import { SegmentedControl } from '../../ui/SegmentedControl';
import { toV2 } from '../forms/upgrade';
import { definitionIssues } from '../forms/validate';
import { definitionWarnings, reviewIssues } from '../forms/validateP5';
import { label, type FormDefinition } from '../forms/types';
import { useDesignActions, useTestFormula, type DesignFormDetail, type Issue } from './api';
import type { BuilderActions } from './actions';
import { Canvas } from './Canvas';
import { FormActions } from './FormActions';
import { HistoryTab } from './HistoryTab';
import { HomeTab } from './HomeTab';
import { currentApproval } from './impact';
import { PublishDialog } from './PublishDialog';
import { TranslationsTab } from './TranslationsTab';
import { DragProvider, type DragPayload } from './dnd/DragLayer';
import {
  canDropPalette, canMove, duplicateItem, insertFromPalette, insertItem, listAt, listKind, moveBy, moveItem, movedItemPath, moveToSection, newItemForKind, removeItem,
  targetForPalette, type ItemRef, type PaletteItem, type Path,
} from './dnd/ops';
import { IssueList } from './IssueList';
import { issueTarget, issuesFromError, type IssueTarget } from './issueErrors';
import { paneLayout } from './paneLayout';
import { allKeys, labelMap } from './keys';
import { Outline } from './Outline';
import { Palette } from './Palette';
import { PreviewTab } from './PreviewTab';
import { PropertyField } from './PropertyField';
import { PropertyPanel } from './PropertyPanel';
import { DOCUMENT_PROPS } from './properties';
import { SettingsTab } from './SettingsTab';
import { setProp } from './setProp';
import { StateBadge } from './StateBadge';
import { withReference } from '../../lib/requestRef';
import type { Approval as PolicyApproval } from '../reporting/model';

/** Editing needs this width (L153); narrower windows are read-only. */
export const EDIT_MIN_WIDTH = 1024;

type Tab = 'build' | 'preview' | 'settings' | 'home' | 'translations' | 'checks' | 'history' | 'json';
type Detail = DesignFormDetail;

export function BuilderScreen({ formKey, detail, initial, onDiscarded }: { formKey: string; detail: Detail; initial: FormDefinition; onDiscarded?: () => void }) {
  const { t } = useTranslation();
  const toast = useToast();
  const qc = useQueryClient();
  const { theme } = useTheme();
  const { width, height } = useWindowDimensions();
  const actionsApi = useDesignActions(formKey);
  const testFormula = useTestFormula();
  const departments = useDepartments();

  const [definition, setDefinition] = useState<FormDefinition>(() => JSON.parse(JSON.stringify(initial)) as FormDefinition);
  const [dirty, setDirty] = useState(false);
  const [tab, setTab] = useState<Tab>('build');
  const [selection, setSelection] = useState<Path>([]);
  const [leftTab, setLeftTab] = useState<'add' | 'outline'>('add');
  // `rev` counts edits; what the server said is shown while it is still about the current draft (R9).
  const [rev, setRev] = useState(0);
  const [serverIssues, setServerIssues] = useState<{ rev: number; issues: Issue[] } | null>(null);
  const [confirm, setConfirm] = useState<'publish' | 'discard' | 'submit' | null>(null);
  const [more, setMore] = useState(false);
  const [contentW, setContentW] = useState(0);
  const [submitRequest, setSubmitRequest] = useState<string | null>(null);
  const [submitNote, setSubmitNote] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const [markedProp, setMarkedProp] = useState<string | null>(null);

  const draftState = detail.draft?.state ?? (detail.draft ? 'draft' : null);
  const wide = width >= EDIT_MIN_WIDTH;
  const inReview = draftState === 'in_review';
  const editable = wide && !inReview && (detail.status !== 'retired');

  // Until the departments load, the form's own owner counts as known, so only a missing owner is reported.
  const unitKeys = useMemo(() => departments.data?.map((d) => d.key) ?? null, [departments.data]);
  const localIssues = useMemo(() => {
    const v2 = toV2(definition);
    const known = unitKeys ?? (typeof v2.owner_department === 'string' ? [v2.owner_department] : []);
    return [...definitionIssues(v2), ...reviewIssues(v2, known), ...definitionWarnings(v2)];
  }, [definition, unitKeys]);
  const issues: Issue[] = serverIssues && serverIssues.rev === rev
    ? serverIssues.issues
    : localIssues.map((i) => ({ ...i, severity: i.severity ?? ('error' as const) }));
  const errors = issues.filter((i) => i.severity !== 'warning');
  const warnings = issues.filter((i) => i.severity === 'warning');
  const nameTaken = issues.find((i) => i.code === 'display_name_taken');
  const propError = nameTaken?.path ? { prop: nameTaken.path, message: t('builder.err.display_name_taken') } : null;

  const labels = useMemo(() => labelMap(definition), [definition]);
  const takenKeys = useMemo(() => allKeys(definition), [definition]);
  const units = useMemo(
    () => (departments.data ?? []).map((d) => ({ value: d.key, label: d.name, hint: d.kind })),
    [departments.data],
  );
  const ctx = useMemo(() => ({
    labelOf: (k: string) => labels.get(k),
    testFormula: (expr: string) => testFormula.mutateAsync({ expr }),
    units,
    sectionKeys: (definition.sections ?? []).map((s) => s.key),
    takenKeys,
  }), [labels, units, definition.sections, takenKeys, testFormula]);

  /** An issue's link: select its section on the Build tab and mark the property it names. */
  const jump = useCallback((target: IssueTarget) => {
    setTab('build');
    setSelection(target.select);
    setMarkedProp(target.prop ?? null);
  }, []);

  const apply = useCallback((next: FormDefinition | null, select?: Path) => {
    if (!next) return;
    setDefinition(next);
    setDirty(true);
    setRev((r) => r + 1);
    setMarkedProp(null);
    if (select) setSelection(select);
  }, []);

  // The owner's request that this version answers (D4, L142): a new form needs one; a change may have one.
  const submitChoices = (detail.requests ?? [])
    .filter((r) => (r.kind === 'new' || r.kind === 'change') && (r.status === 'open' || r.status === 'building'))
    .map((r) => ({ value: String(r.id), label: `#${r.id} ${r.title}` }));
  const approval = currentApproval(detail.approvals);

  const builderActions: BuilderActions = useMemo(() => ({
    select: setSelection,
    move: (ref, delta) => apply(moveBy(definition, ref, delta), [...ref.list, ref.index + delta]),
    moveToSection: (ref, sectionPath) => apply(moveToSection(definition, ref, sectionPath), movedItemPath(definition, ref, sectionPath) ?? sectionPath),
    duplicate: (ref) => apply(duplicateItem(definition, ref), [...ref.list, ref.index + 1]),
    remove: (ref) => apply(removeItem(definition, ref), ref.list.length > 1 ? ref.list.slice(0, -1) : []),
    addFromPalette: (item: PaletteItem) => {
      const target = targetForPalette(definition, selection, item);
      if (target) apply(insertFromPalette(definition, item, target), [...target.list, target.index]);
    },
    addTo: (list: Path) => {
      const kind = listKind(definition, list);
      const item = kind ? newItemForKind(kind, new Set(takenKeys)) : null;
      const at = listAt(definition, list)?.length ?? 0;
      if (item) apply(insertItem(definition, { list, index: at }, item), [...list, at]);
    },
  }), [apply, definition, selection, takenKeys]);

  const onDrop = useCallback((payload: DragPayload, target: ItemRef) => {
    if ('from' in payload) {
      const from = payload.from;
      const sameList = from.list.join('/') === target.list.join('/');
      const idx = sameList && from.index < target.index ? target.index - 1 : target.index;
      apply(moveItem(definition, from, target), [...target.list, idx]);
    } else {
      apply(insertFromPalette(definition, payload.palette, target), [...target.list, target.index]);
    }
  }, [apply, definition]);

  /** A drop place takes only what fits its list (a section into the section list, a field into a field list). */
  const accepts = useCallback((payload: DragPayload, list: Path) => (
    'from' in payload ? canMove(definition, payload.from, { list, index: 0 }) : canDropPalette(definition, payload.palette, list)
  ), [definition]);

  /** What a refused save, submit or publish carried; a taken name also opens the field it is about. */
  const showRefusal = (found: Issue[]) => {
    setServerIssues({ rev, issues: found });
    const target = found[0]?.code === 'display_name_taken' ? issueTarget(found[0].path) : null;
    if (target) jump(target);
  };

  const save = async () => {
    setNotice(null);
    try {
      const res = await actionsApi.saveDraft.mutateAsync(definition);
      setDirty(false);
      setServerIssues({ rev, issues: res.issues ?? [] });
      toast.success(t('admin.draft_saved'));
    } catch (e) {
      const found = issuesFromError(e);
      if (found) showRefusal(found);
      // A taken name is said by the problems list and under its field, not a third time here.
      if (found?.[0]?.code === 'display_name_taken') return;
      setNotice(e instanceof ApiError && e.code === 'draft_in_review' ? withReference(t('builder.err.draft_in_review'), e) : e instanceof Error ? e.message : t('admin.save_failed'));
    }
  };

  const run = async (kind: 'submit' | 'withdraw' | 'publish' | 'discard', policy?: PolicyApproval) => {
    setConfirm(null);
    try {
      if (kind === 'submit') {
        const request_id = submitRequest ?? (submitChoices.length === 1 ? submitChoices[0].value : null);
        await actionsApi.submitReview.mutateAsync({ ...(request_id ? { request_id: Number(request_id) } : {}), ...(submitNote.trim() ? { note: submitNote.trim() } : {}) });
        toast.success(t('builder.submitted_for_review'));
      }
      if (kind === 'withdraw') { await actionsApi.withdrawReview.mutateAsync(); toast.success(t('builder.review_withdrawn')); }
      if (kind === 'discard') { await actionsApi.discardDraft.mutateAsync();
        // The screen starts over from the published version, so wait until the route has it.
        await qc.refetchQueries({ queryKey: ['design-form', formKey] });
        toast.success(t('admin.draft_discarded')); onDiscarded?.(); }
      if (kind === 'publish') {
        const res = await actionsApi.publish.mutateAsync(policy ? { approval: policy } : {});
        toast.success(t('admin.published_version', { v: res.version, extra: res.applies_to ? ` — ${t('admin.applies_from', { label: res.applies_to.label })}` : '' }));
      }
      setDirty(false);
    } catch (e) {
      const found = issuesFromError(e);
      if (found) showRefusal(found);
      if (found?.[0]?.code === 'display_name_taken') return;
      // L265.1: the rule in force changed since the dialog read it; ask again, with the approval boxes.
      if (e instanceof ApiError && e.code === 'policy_approval_required') {
        void qc.invalidateQueries({ queryKey: ['design-impact', formKey] });
        setConfirm('publish');
      }
      setNotice(e instanceof ApiError ? withReference(t(`builder.err.${e.code}`, { defaultValue: e.message }), e) : e instanceof Error ? e.message : t('admin.publish_failed'));
    }
  };

  const canvasScroll = useRef<ScrollViewInstance>(null);
  const canvasPane = useRef<HostInstance>(null);
  const scrollY = useRef(0);

  const tabs = [
    { value: 'build', label: t('builder.tab_build') },
    { value: 'preview', label: t('common.preview') },
    ...(wide ? [
      { value: 'settings', label: t('admin.settings') },
      { value: 'home', label: t('builder.tab_home') },
      { value: 'translations', label: t('builder.tab_translations') },
      { value: 'checks', label: t('admin.tab_checks') },
    ] : []),
    { value: 'history', label: t('builder.tab_history') },
    { value: 'json', label: 'JSON' },
  ];
  // The panes are sized from the width of the content (the window less the sidebar and padding), not of the window (R19).
  const paneH = Math.max(520, height - 300);
  const layout = paneLayout(contentW || width);
  const leftW = layout.left;
  const rightW = layout.right;

  return (
    <Screen style={{ maxWidth: 1600 }}>
      <View style={styles.header}>
        <View style={{ flex: 1, minWidth: 220 }}>
          <Text style={[styles.title, { color: theme.text }]}>{label(definition.title) || definition.key}</Text>
          <Text style={[styles.hint, { color: theme.textSoft }]}>
            {definition.key}
            {detail.draft_version ? ` · ${t('admin.draft_v', { v: detail.draft_version })}` : ` · ${t('admin.no_draft')}`}
            {detail.published_version ? ` · ${t('admin.published_v', { v: detail.published_version })}` : ''}
            {dirty ? ` · ${t('admin.unsaved_changes')}` : ''}
          </Text>
        </View>
        <StateBadge state={detail.state ?? (draftState === 'in_review' ? 'in_review' : detail.draft ? 'draft' : 'published')} />
      </View>

      {!wide ? (
        <View style={[styles.banner, { borderColor: theme.warnBorder, backgroundColor: theme.surface1 }]} accessibilityRole="alert">
          <Text style={[styles.bannerText, { color: theme.warnText }]}>{t('builder.open_on_computer')}</Text>
        </View>
      ) : inReview ? (
        <View style={[styles.banner, { borderColor: theme.borderStrong, backgroundColor: theme.surface1 }]}>
          <Text style={[styles.bannerText, { color: theme.text }]}>{t('builder.in_review_locked')}</Text>
        </View>
      ) : null}

      {wide ? (
        <View style={styles.actions}>
          <NeuButton title={t('admin.save_draft')} onPress={save} loading={actionsApi.saveDraft.isPending} disabled={!dirty || !editable} />
          {draftState === 'draft' ? <NeuButton title={t('builder.submit_review')} variant="secondary" onPress={() => setConfirm('submit')} disabled={dirty || errors.length > 0} /> : null}
          {inReview ? <NeuButton title={t('builder.withdraw_review')} variant="secondary" onPress={() => void run('withdraw')} loading={actionsApi.withdrawReview.isPending} /> : null}
          {inReview ? <NeuButton title={t('common.publish')} onPress={() => setConfirm('publish')} disabled={!detail.can_publish} loading={actionsApi.publish.isPending} /> : null}
          {draftState === 'draft' ? <NeuButton title={t('common.discard')} variant="danger" onPress={() => setConfirm('discard')} /> : null}
          <NeuButton title={t('builder.actions.more')} variant="ghost" onPress={() => setMore(true)} />
        </View>
      ) : null}
      {notice ? <Text style={[styles.notice, { color: theme.accent }]} accessibilityLiveRegion="polite">{notice}</Text> : null}

      {errors.length > 0 || warnings.length > 0 ? (
        <GlassCard style={[styles.issueCard, { borderColor: errors.length ? theme.dangerBorder : theme.warnBorder }]}>
          <Text style={[styles.issueTitle, { color: errors.length ? theme.danger : theme.warnText }]}>
            {errors.length ? t('builder.issues_errors', { count: errors.length }) : t('builder.issues_warnings', { count: warnings.length })}
          </Text>
          <IssueList issues={[...errors, ...warnings]} definition={definition} onJump={jump} />
          {errors.length + warnings.length > 8 ? <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.issues_more', { count: errors.length + warnings.length - 8 })}</Text> : null}
        </GlassCard>
      ) : null}

      <SegmentedControl options={tabs} value={tab} onChange={(v) => setTab(v as Tab)} accessibilityLabel={t('builder.tabs')} />

      <View style={{ marginTop: 12 }} onLayout={(e) => setContentW(Math.round(e.nativeEvent.layout.width))}>
        {tab === 'build' && (
          wide ? (
            <DragProvider onDrop={onDrop} accepts={accepts} autoScroll={{ ref: canvasScroll, pane: canvasPane, getY: () => scrollY.current }}>
              <View style={[styles.panes, { height: paneH }]}>
                <ScrollView style={[styles.left, { width: leftW, borderColor: theme.border, backgroundColor: theme.surface1 }]} contentContainerStyle={styles.leftPad}>
                  {editable ? (
                    <SegmentedControl
                      options={[{ value: 'add', label: t('builder.palette') }, { value: 'outline', label: t('builder.outline') }]}
                      value={leftTab}
                      onChange={(v) => setLeftTab(v as 'add' | 'outline')}
                      accessibilityLabel={t('builder.left_tabs')}
                    />
                  ) : null}
                  {editable && leftTab === 'add' ? <Palette onAdd={builderActions.addFromPalette} /> : (
                    <Outline definition={definition} selection={selection} actions={builderActions} readOnly={!editable} />
                  )}
                </ScrollView>
                <View ref={canvasPane} collapsable={false} style={styles.centre}>
                  <ScrollView
                    ref={canvasScroll}
                    scrollEventThrottle={16}
                    onScroll={(e) => { scrollY.current = e.nativeEvent.contentOffset.y; }}
                    contentContainerStyle={styles.centrePad}
                  >
                    <Canvas definition={definition} selection={selection} actions={builderActions} readOnly={!editable} />
                  </ScrollView>
                </View>
                {layout.stacked ? null : (
                  <View style={[styles.right, { width: rightW, borderColor: theme.border, backgroundColor: theme.surface1 }]}>
                    <PropertyPanel definition={definition} selection={selection} ctx={ctx} disabled={!editable} markedProp={markedProp} propError={propError} onChange={(next) => apply(next)} />
                  </View>
                )}
              </View>
              {layout.stacked ? (
                <View style={[styles.rightStacked, { borderColor: theme.border, backgroundColor: theme.surface1 }]}>
                  <PropertyPanel definition={definition} selection={selection} ctx={ctx} disabled={!editable} markedProp={markedProp} propError={propError} onChange={(next) => apply(next)} />
                </View>
              ) : null}
            </DragProvider>
          ) : (
            <GlassCard>
              <DragProvider onDrop={onDrop}>
                <Outline definition={definition} selection={selection} actions={builderActions} readOnly />
              </DragProvider>
            </GlassCard>
          )
        )}
        {tab === 'preview' && <PreviewTab formKey={formKey} definition={definition} />}
        {tab === 'settings' && (
          <SettingsTab formKey={formKey} detail={detail} definition={definition} readOnly={!editable} dirty={dirty} ctx={ctx} onChange={(next) => apply(next)} />
        )}
        {tab === 'home' && <HomeTab formKey={formKey} detail={detail} definition={definition} readOnly={!wide || detail.status === 'retired'} />}
        {tab === 'translations' && (
          <TranslationsTab definition={definition} readOnly={!editable} published={detail.published !== null} onChange={(next) => apply(next)} />
        )}
        {tab === 'history' && <HistoryTab detail={detail} />}
        {tab === 'checks' && (
          <GlassCard>
            <Text style={[styles.subtitle, { color: theme.text }]}>{t('admin.checks_subtitle')}</Text>
            <PropertyField
              def={DOCUMENT_PROPS.find((p) => p.key === 'checks')!}
              value={definition.checks}
              ctx={{ ...ctx, columnKeys: [] }}
              disabled={!editable}
              onChange={(v) => apply(setProp(definition, [], 'checks', v))}
            />
          </GlassCard>
        )}
        {tab === 'json' && (
          <GlassCard>
            <Text style={[styles.json, { color: theme.text }]} selectable>{JSON.stringify(definition, null, 2)}</Text>
          </GlassCard>
        )}
      </View>

      <Modal visible={confirm === 'submit'} onClose={() => setConfirm(null)} title={t('builder.submit_review')}>
        <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.submit_explainer')}</Text>
        {submitChoices.length > 0 ? (
          <NeuSelect label={t('builder.linked_request')} value={submitRequest ?? (submitChoices.length === 1 ? submitChoices[0].value : null)} options={submitChoices} placeholder={t('builder.pick_request')} onChange={setSubmitRequest} />
        ) : detail.published_version === null ? (
          <Text style={[styles.issue, { color: theme.danger }]}>{t('builder.submit_needs_request')}</Text>
        ) : null}
        <NeuInput label={t('builder.submit_note')} variant="multiline" value={submitNote} onChangeText={setSubmitNote} />
        <NeuButton title={t('builder.submit_review')} onPress={() => void run('submit')} loading={actionsApi.submitReview.isPending} />
      </Modal>
      <PublishDialog
        visible={confirm === 'publish'}
        onClose={() => setConfirm(null)}
        formKey={formKey}
        version={detail.draft?.version ?? null}
        approval={approval}
        busy={actionsApi.publish.isPending}
        onPublish={(policy) => void run('publish', policy)}
      />
      {more ? <FormActions detail={detail} visible onClose={() => setMore(false)} /> : null}
      <Modal visible={confirm === 'discard'} onClose={() => setConfirm(null)} title={t('admin.discard_draft')}>
        <Text style={[styles.hint, { color: theme.textSoft }]}>{t('admin.discard_explainer')}</Text>
        <NeuButton title={t('admin.discard_draft')} variant="danger" onPress={() => void run('discard')} loading={actionsApi.discardDraft.isPending} />
      </Modal>
    </Screen>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', alignItems: 'flex-start', gap: 12, marginBottom: 8, flexWrap: 'wrap' },
  title: { fontSize: FontSize.lg, fontWeight: '800' },
  hint: { fontSize: FontSize.sm, marginTop: 2, marginBottom: 8 },
  banner: { borderWidth: 1, padding: 12, marginBottom: 8 },
  bannerText: { fontSize: FontSize.sm, fontWeight: '600' },
  actions: { flexDirection: 'row', gap: 8, marginBottom: 8, flexWrap: 'wrap' },
  notice: { marginVertical: 6 },
  issueCard: { marginVertical: 8, borderWidth: 1 },
  issueTitle: { fontWeight: '700', marginBottom: 4 },
  issue: { fontSize: FontSize.sm, marginVertical: 2 },
  subtitle: { fontWeight: '700', marginBottom: 8 },
  json: { fontFamily: 'monospace', fontSize: 11 },
  panes: { flexDirection: 'row', gap: 12 },
  left: { borderWidth: 1, flexGrow: 0, flexShrink: 0 },
  leftPad: { padding: 12 },
  centre: { flex: 1, minWidth: 0 },
  centrePad: { paddingBottom: 40 },
  right: { borderWidth: 1, flexGrow: 0, flexShrink: 0 },
  rightStacked: { borderWidth: 1, height: 360, marginTop: 12 },
});
