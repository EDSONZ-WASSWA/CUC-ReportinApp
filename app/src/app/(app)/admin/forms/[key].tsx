import { useLocalSearchParams } from 'expo-router';
import { useMemo, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize } from '../../../../constants/theme';
import { useDesignActions, useDesignForm, useTestFormula, type Issue } from '../../../../features/builder/api';
import { summarizeFormula } from '../../../../features/builder/formulaSummary';
import { allKeys, describeIssuePath, labelMap, suggestKey, uniqueKey } from '../../../../features/builder/keys';
import { generateSampleAnswers } from '../../../../features/builder/sampleAnswers';
import { recalculate } from '../../../../features/forms/calc';
import { FormRenderer } from '../../../../features/forms/renderer/FormRenderer';
import { label, type FieldDef, type FormDefinition, type SectionDef } from '../../../../features/forms/types';
import { ApiError } from '../../../../lib/api';
import { GlassCard } from '../../../../ui/GlassCard';
import { Modal } from '../../../../ui/Modal';
import { NeuButton } from '../../../../ui/NeuButton';
import { NeuInput } from '../../../../ui/NeuInput';
import { Screen } from '../../../../ui/Screen';
import { SegmentedControl } from '../../../../ui/SegmentedControl';
import { EmptyState, ErrorState, SkeletonBlock } from '../../../../ui/states';

type Tab = 'sections' | 'checks' | 'settings' | 'preview' | 'json';
type Check = { id?: string; severity?: string; expr?: string; message?: { en?: string; lg?: string } };

const LAYOUTS = ['fields', 'table', 'repeating_table', 'church_table', 'two_column_items', 'matrix', 'blocks', 'narrative'];
const CONTAINERS: Record<string, string> = {
  fields: 'fields', narrative: 'fields',
  table: 'rows', repeating_table: 'rows',
  two_column_items: 'items', matrix: 'items', church_table: 'columns',
};
const FIELD_TYPES = ['integer', 'decimal', 'percent', 'currency', 'text', 'long_text', 'date', 'yes_no', 'single_choice', 'multi_choice', 'attachment', 'auto', 'calculated', 'declaration', 'heading', 'blank'];

/** Form builder editor — edits the draft definition, saves, publishes. */
export default function DesignEditor() {
  const { key } = useLocalSearchParams<{ key: string }>();
  const detail = useDesignForm(key ?? null);

  if (detail.isLoading) return <Screen><SkeletonBlock lines={5} /></Screen>;
  if (detail.isError || !detail.data) return <Screen><ErrorState message="Could not load the form" onRetry={() => detail.refetch()} /></Screen>;

  const source = detail.data.draft?.definition ?? detail.data.published?.definition ?? null;
  if (!source) return <Screen><EmptyState title="Nothing to edit" hint="This form has no published or draft version." /></Screen>;

  // Keying by draft version/updated_at resets local edits when the server returns
  // a new draft (after save/publish/discard) without an effect.
  return (
    <Editor
      key={`${detail.data.key}:${detail.data.draft_version ?? 'pub'}:${detail.data.draft?.updated_at ?? detail.data.published_at ?? ''}`}
      formKey={detail.data.key}
      detail={detail.data}
      initial={source}
    />
  );
}

function Editor({ formKey, detail, initial }: { formKey: string; detail: NonNullable<ReturnType<typeof useDesignForm>['data']>; initial: FormDefinition }) {
  const actions = useDesignActions(formKey);
  const testFormula = useTestFormula();

  const [definition, setDefinition] = useState<FormDefinition>(() => JSON.parse(JSON.stringify(initial)) as FormDefinition);
  const [dirty, setDirty] = useState(false);
  const [tab, setTab] = useState<Tab>('sections');
  const [sectionIndex, setSectionIndex] = useState(0);
  const [issues, setIssues] = useState<Issue[]>([]);
  const [confirm, setConfirm] = useState<'publish' | 'discard' | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const labels = useMemo(() => (definition ? labelMap(definition) : new Map<string, string>()), [definition]);
  const labelOf = useMemo(() => (k: string) => labels.get(k), [labels]);
  const taken = useMemo(() => (definition ? allKeys(definition) : new Set<string>()), [definition]);


  const update = (mutate: (d: FormDefinition) => void) => {
    const next = JSON.parse(JSON.stringify(definition)) as FormDefinition;
    mutate(next);
    setDefinition(next);
    setDirty(true);
  };

  const save = async () => {
    setIssues([]);
    setNotice(null);
    try {
      await actions.saveDraft.mutateAsync(definition);
      setDirty(false);
      setNotice('Draft saved.');
    } catch (e) {
      if (e instanceof ApiError && e.status === 422 && e.fields) {
        setIssues(Object.entries(e.fields).map(([path, msgs]) => ({ path, message: msgs.join('; ') })));
      }
      setNotice(e instanceof Error ? e.message : 'Save failed');
    }
  };

  const publish = async () => {
    setConfirm(null);
    try {
      const res = await actions.publish.mutateAsync();
      setDirty(false);
      setNotice(`Published v${res.version}${res.applies_to ? ` — applies from ${res.applies_to.label}` : ''}.`);
    } catch (e) {
      setNotice(e instanceof Error ? e.message : 'Publish failed');
    }
  };

  const discard = async () => {
    setConfirm(null);
    await actions.discardDraft.mutateAsync();
    setDirty(false);
    setNotice('Draft discarded.');
  };

  const section = definition.sections?.[sectionIndex];
  const container = section ? (CONTAINERS[section.layout] ?? 'fields') : 'fields';
  const elements = (section?.[container as 'fields'] as FieldDef[] | undefined) ?? [];

  return (
    <Screen>
      <View style={styles.header}>
        <View style={{ flex: 1 }}>
          <Text style={styles.title}>{label(definition.title)}</Text>
          <Text style={styles.hint}>
            {definition.key} · {detail.draft_version ? `draft v${detail.draft_version}` : 'no draft'}
            {detail.published_version ? ` · published v${detail.published_version}` : ''}
            {dirty ? ' · unsaved changes' : ''}
          </Text>
        </View>
      </View>

      <View style={styles.actions}>
        <NeuButton title="Save draft" onPress={save} loading={actions.saveDraft.isPending} disabled={!dirty} />
        <NeuButton title="Publish" variant="secondary" onPress={() => setConfirm('publish')} disabled={dirty || !detail.draft_version && !detail.draft} />
        {detail.draft_version || detail.draft ? (
          <NeuButton title="Discard" variant="danger" onPress={() => setConfirm('discard')} />
        ) : null}
      </View>
      {notice ? <Text style={styles.notice}>{notice}</Text> : null}
      {issues.length ? (
        <GlassCard style={styles.issueCard}>
          <Text style={styles.issueTitle}>Definition problems</Text>
          {issues.map((i, n) => (
            <Text key={n} style={styles.issue}>
              {i.path ? `${describeIssuePath(i.path, definition)}: ` : ''}{i.message}
            </Text>
          ))}
        </GlassCard>
      ) : null}

      <SegmentedControl
        options={[
          { value: 'sections', label: 'Sections' },
          { value: 'checks', label: 'Checks' },
          { value: 'settings', label: 'Settings' },
          { value: 'preview', label: 'Preview' },
          { value: 'json', label: 'JSON' },
        ]}
        value={tab}
        onChange={(v) => setTab(v as Tab)}
      />

      {tab === 'sections' && (
        <View>
          <View style={styles.sectionPicker}>
            <ScrollView horizontal showsHorizontalScrollIndicator={false}>
              {(definition.sections ?? []).map((s, i) => (
                <Pressable key={s.key ?? i} onPress={() => setSectionIndex(i)} style={[styles.chip, i === sectionIndex && styles.chipActive]}>
                  <Text style={[styles.chipText, i === sectionIndex && styles.chipTextActive]}>{s.key}</Text>
                </Pressable>
              ))}
              <Pressable
                style={styles.chip}
                accessibilityRole="button"
                onPress={() =>
                  update((d) => {
                    const k = uniqueKey(suggestKey(`section_${(d.sections?.length ?? 0) + 1}`), taken);
                    (d.sections ??= []).push({ key: k, title: { en: 'New section' }, layout: 'fields', fields: [] });
                    setSectionIndex((d.sections ?? []).length - 1);
                  })
                }
              >
                <Text style={styles.chipText}>+ Add</Text>
              </Pressable>
            </ScrollView>
          </View>

          {section ? (
            <GlassCard style={styles.card}>
              <View style={styles.row}>
                <NeuInput label="Section key" value={section.key} onChangeText={(v) => update((d) => { d.sections![sectionIndex].key = v; })} />
                <NeuInput label="Title (EN)" value={label(section.title)} onChangeText={(v) => update((d) => { d.sections![sectionIndex].title = { ...(d.sections![sectionIndex].title as object), en: v }; })} />
                <NeuInput label="Title (LG)" value={(section.title as { lg?: string })?.lg ?? ''} onChangeText={(v) => update((d) => { d.sections![sectionIndex].title = { ...(d.sections![sectionIndex].title as object), lg: v }; })} />
              </View>
              <Text style={styles.fieldLabel}>Layout</Text>
              <SegmentedControl options={LAYOUTS.map((l) => ({ value: l, label: l }))} value={section.layout} onChange={(l) => update((d) => { d.sections![sectionIndex].layout = l as SectionDef['layout']; })} />
              <View style={styles.rowButtons}>
                <NeuButton title="Move up" variant="secondary" disabled={sectionIndex === 0} onPress={() => update((d) => { const s = d.sections!; [s[sectionIndex - 1], s[sectionIndex]] = [s[sectionIndex], s[sectionIndex - 1]]; setSectionIndex(sectionIndex - 1); })} />
                <NeuButton title="Move down" variant="secondary" disabled={sectionIndex >= (definition.sections?.length ?? 1) - 1} onPress={() => update((d) => { const s = d.sections!; [s[sectionIndex], s[sectionIndex + 1]] = [s[sectionIndex + 1], s[sectionIndex]]; setSectionIndex(sectionIndex + 1); })} />
                <NeuButton title="Remove section" variant="danger" onPress={() => update((d) => { d.sections!.splice(sectionIndex, 1); setSectionIndex(Math.max(0, sectionIndex - 1)); })} />
              </View>
            </GlassCard>
          ) : null}

          {section && container !== 'columns' ? (
            <ElementList
              title={`${container} in ${section.key}`}
              elements={elements}
              taken={taken}
              labelOf={labelOf}
              onTest={(expr) => testFormula.mutateAsync({ expr })}
              onChange={(next) => update((d) => { (d.sections![sectionIndex] as Record<string, unknown>)[container] = next; })}
            />
          ) : null}
          {section && container === 'columns' ? (
            <ElementList
              title={`columns in ${section.key}`}
              elements={(section.columns as FieldDef[] | undefined) ?? []}
              taken={taken}
              labelOf={labelOf}
              onTest={(expr) => testFormula.mutateAsync({ expr })}
              onChange={(next) => update((d) => { d.sections![sectionIndex].columns = next; })}
            />
          ) : null}
        </View>
      )}

      {tab === 'checks' && (
        <GlassCard style={styles.card}>
          <Text style={styles.subtitle}>Form checks (error blocks submission; warning needs acknowledgement)</Text>
          {((definition.checks ?? []) as Check[]).map((c, i) => (
            <View key={i} style={styles.checkRow}>
              <NeuInput label="ID" value={c.id ?? ''} onChangeText={(v) => update((d) => { ((d.checks ?? []) as Check[])[i].id = v; })} />
              <SegmentedControl
                options={[{ value: 'error', label: 'error' }, { value: 'warning', label: 'warning' }]}
                value={c.severity ?? 'error'}
                onChange={(v) => update((d) => { ((d.checks ?? []) as Check[])[i].severity = v; })}
              />
              <NeuInput label="Expression" value={c.expr ?? ''} onChangeText={(v) => update((d) => { ((d.checks ?? []) as Check[])[i].expr = v; })} />
              {c.expr ? <FormulaHelp expr={c.expr} labelOf={labelOf} onTest={(expr) => testFormula.mutateAsync({ expr })} /> : null}
              <NeuInput label="Message (EN)" value={c.message?.en ?? ''} onChangeText={(v) => update((d) => { ((d.checks ?? []) as Check[])[i].message = { ...((d.checks as Check[])[i].message), en: v }; })} />
              <NeuInput label="Message (LG)" value={c.message?.lg ?? ''} onChangeText={(v) => update((d) => { ((d.checks ?? []) as Check[])[i].message = { ...((d.checks as Check[])[i].message), lg: v }; })} />
              <NeuButton title="Remove check" variant="danger" onPress={() => update((d) => { (d.checks as Check[]).splice(i, 1); })} />
            </View>
          ))}
          <NeuButton title="Add check" variant="secondary" onPress={() => update((d) => { (d.checks as Check[]).push({ id: `check_${(d.checks?.length ?? 0) + 1}`, severity: 'error', expr: '', message: { en: '' } }); })} />
        </GlassCard>
      )}

      {tab === 'settings' && (
        <GlassCard style={styles.card}>
          <NeuInput label="Title (EN)" value={label(definition.title)} onChangeText={(v) => update((d) => { d.title = { ...(d.title as object), en: v }; })} />
          <NeuInput label="Title (LG)" value={(definition.title as { lg?: string })?.lg ?? ''} onChangeText={(v) => update((d) => { d.title = { ...(d.title as object), lg: v }; })} />
          <Text style={styles.fieldLabel}>Cycle</Text>
          <SegmentedControl
            options={[{ value: 'monthly', label: 'Monthly' }, { value: 'quarterly', label: 'Quarterly' }, { value: 'biannual', label: 'Biannual' }]}
            value={definition.cycle ?? 'quarterly'}
            onChange={(v) => update((d) => { d.cycle = v; })}
          />
          <Text style={styles.fieldLabel}>Subject level</Text>
          <SegmentedControl
            options={[{ value: 'district', label: 'District' }, { value: 'zone', label: 'Zone' }]}
            value={definition.subject_level ?? 'district'}
            onChange={(v) => update((d) => { d.subject_level = v; })}
          />
          <NeuInput
            label="Due offset (days after period end — overrides the global rule)"
            keyboardType="number-pad"
            value={String((definition as Record<string, { offset_days?: number }>).due_rule?.offset_days ?? '')}
            onChangeText={(v) => update((d) => { (d as Record<string, unknown>).due_rule = v.trim() === '' ? null : { offset_days: Number(v) }; })}
          />
          <NeuInput label="Owner department (key)" value={definition.owner_department ?? ''} onChangeText={(v) => update((d) => { d.owner_department = v.trim() || null; })} />
          <Text style={styles.fieldLabel}>Scope switch (per church / whole district)</Text>
          <SegmentedControl
            options={[{ value: 'off', label: 'Off' }, { value: 'on', label: 'On' }]}
            value={(definition as Record<string, unknown>).scope_switch ? 'on' : 'off'}
            onChange={(v) => update((d) => { (d as Record<string, unknown>).scope_switch = v === 'on' ? true : null; })}
          />
        </GlassCard>
      )}

      {tab === 'preview' && (
        <PreviewPane definition={definition} />
      )}

      {tab === 'json' && (
        <GlassCard style={styles.card}>
          <Text style={styles.json}>{JSON.stringify(definition, null, 2)}</Text>
        </GlassCard>
      )}

      <Modal visible={confirm === 'publish'} onClose={() => setConfirm(null)} title="Publish draft">
        <Text style={styles.hint}>
          Publishing makes this version current for periods that have not opened yet
          {detail.applies_to ? ` — starting ${detail.applies_to.label}` : ''}.
          Reports already drafted or submitted keep the version they were created with.
        </Text>
        {dirty ? <Text style={styles.issue}>Save the draft first.</Text> : null}
        <NeuButton title="Publish" onPress={publish} disabled={dirty} loading={actions.publish.isPending} />
      </Modal>
      <Modal visible={confirm === 'discard'} onClose={() => setConfirm(null)} title="Discard draft">
        <Text style={styles.hint}>Discard the unpublished draft? The published version is untouched.</Text>
        <NeuButton title="Discard draft" variant="danger" onPress={discard} loading={actions.discardDraft.isPending} />
      </Modal>
    </Screen>
  );
}

/** Live preview of the draft with generated sample answers (never persisted). */
function PreviewPane({ definition }: { definition: FormDefinition }) {
  const preview = useMemo(() => {
    const answers = generateSampleAnswers(definition);
    return recalculate(definition.sections ?? [], answers);
  }, [definition]);
  return <FormRenderer definition={definition} answers={preview} readOnly />;
}

/** Plain-language summary + server test button under a formula input. */
function FormulaHelp({ expr, labelOf, onTest }: { expr: string; labelOf: (k: string) => string | undefined; onTest: (expr: string) => Promise<unknown> }) {
  const [result, setResult] = useState<string | null>(null);
  const summary = summarizeFormula(expr, labelOf);
  return (
    <View>
      {summary.error ? <Text style={styles.issue}>Parse: {summary.error}</Text> : <Text style={styles.hint}>≈ {summary.text}</Text>}
      <Pressable accessibilityRole="button" onPress={() => { setResult(null); void onTest(expr).then((r) => setResult(JSON.stringify((r as { value: unknown }).value ?? (r as { error: string }).error))); }}>
        <Text style={styles.testLink}>Test on server</Text>
      </Pressable>
      {result ? <Text style={styles.hint}>Server result: {result}</Text> : null}
    </View>
  );
}

/** Element list editor: add/remove/reorder fields (or rows/items/columns). */
function ElementList({
  title,
  elements,
  taken,
  labelOf,
  onChange,
  onTest,
}: {
  title: string;
  elements: FieldDef[];
  taken: Set<string>;
  labelOf: (k: string) => string | undefined;
  onChange: (next: FieldDef[]) => void;
  onTest: (expr: string) => Promise<unknown>;
}) {
  const patch = (i: number, p: Partial<FieldDef>) => onChange(elements.map((el, j) => (j === i ? { ...el, ...p } : el)));
  const move = (i: number, dir: -1 | 1) => {
    const next = [...elements];
    const t = i + dir;
    if (t < 0 || t >= next.length) return;
    [next[i], next[t]] = [next[t], next[i]];
    onChange(next);
  };

  return (
    <GlassCard style={styles.card}>
      <Text style={styles.subtitle}>{title}</Text>
      {elements.map((el, i) => {
        const dupe = el.key ? [...taken].filter((k) => k === el.key).length > 1 : false;
        return (
          <View key={i} style={styles.element}>
            <View style={styles.row}>
              <View style={{ flex: 1 }}>
                <NeuInput
                  label="Key"
                  value={el.key}
                  error={dupe ? 'Duplicate key' : undefined}
                  onChangeText={(v) => patch(i, { key: v })}
                  autoCapitalize="none"
                />
              </View>
              <View style={styles.elButtons}>
                <Pressable accessibilityRole="button" onPress={() => move(i, -1)}><Text style={styles.move}>↑</Text></Pressable>
                <Pressable accessibilityRole="button" onPress={() => move(i, 1)}><Text style={styles.move}>↓</Text></Pressable>
                <Pressable accessibilityRole="button" onPress={() => onChange(elements.filter((_, j) => j !== i))}><Text style={styles.remove}>✕</Text></Pressable>
              </View>
            </View>
            <NeuInput label="Label (EN)" value={label(el.label)} onChangeText={(v) => patch(i, { label: { ...(el.label as object), en: v } })} />
            <NeuInput label="Label (LG)" value={(el.label as { lg?: string })?.lg ?? ''} onChangeText={(v) => patch(i, { label: { ...(el.label as object), lg: v } })} />
            <Text style={styles.fieldLabel}>Type</Text>
            <SegmentedControl options={FIELD_TYPES.map((t) => ({ value: t, label: t }))} value={el.type ?? 'integer'} onChange={(v) => patch(i, { type: v as FieldDef['type'] })} />
            <View style={styles.row}>
              <NeuInput label="Min" keyboardType="number-pad" value={el.min === undefined ? '' : String(el.min)} onChangeText={(v) => patch(i, { min: v === '' ? undefined : Number(v) })} />
              <NeuInput label="Max" keyboardType="number-pad" value={el.max === undefined ? '' : String(el.max)} onChangeText={(v) => patch(i, { max: v === '' ? undefined : Number(v) })} />
            </View>
            <View style={styles.toggles}>
              <Toggle label="Required" value={!!el.required} onChange={(v) => patch(i, { required: v })} />
              <Toggle label="N/A allowed" value={!!el.na} onChange={(v) => patch(i, { na: v })} />
              <Toggle label="Zero allowed" value={el.zero !== 'not_allowed'} onChange={(v) => patch(i, { zero: v ? 'allowed' : 'not_allowed' })} />
              <Toggle label="Carry forward" value={!!el.carry_forward} onChange={(v) => patch(i, { carry_forward: v })} />
              <Toggle label="Read only" value={!!el.read_only} onChange={(v) => patch(i, { read_only: v })} />
            </View>
            <NeuInput label="Formula (calc)" value={el.calc ?? ''} autoCapitalize="none" onChangeText={(v) => patch(i, { calc: v || undefined })} />
            {el.calc ? <FormulaHelp expr={el.calc} labelOf={labelOf} onTest={onTest} /> : null}
          </View>
        );
      })}
      <NeuButton
        title="Add element"
        variant="secondary"
        onPress={() => {
          const k = uniqueKey(suggestKey(`field_${elements.length + 1}`), taken);
          onChange([...elements, { key: k, type: 'integer', label: { en: 'New field' }, required: false }]);
        }}
      />
    </GlassCard>
  );
}

function Toggle({ label: text, value, onChange }: { label: string; value: boolean; onChange: (v: boolean) => void }) {
  return (
    <Pressable accessibilityRole="button" onPress={() => onChange(!value)} style={styles.toggle}>
      <View style={[styles.box, value && styles.boxOn]}>{value ? <Text style={styles.tick}>✓</Text> : null}</View>
      <Text style={styles.toggleText}>{text}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', marginBottom: 8 },
  title: { fontSize: FontSize.lg, fontWeight: '800', color: Colors.navy },
  hint: { fontSize: FontSize.sm, color: Colors.inkSoft, marginTop: 2, marginBottom: 8 },
  notice: { color: Colors.navy, marginVertical: 6 },
  actions: { flexDirection: 'row', gap: 8, marginBottom: 8, flexWrap: 'wrap' },
  card: { marginTop: 12 },
  issueCard: { marginVertical: 8, borderColor: Colors.danger, borderWidth: 1 },
  issueTitle: { fontWeight: '700', color: Colors.danger, marginBottom: 4 },
  issue: { color: Colors.danger, fontSize: FontSize.sm, marginVertical: 2 },
  subtitle: { fontWeight: '700', color: Colors.navy, marginBottom: 8 },
  sectionPicker: { marginTop: 12 },
  chip: { paddingHorizontal: 12, paddingVertical: 6, borderRadius: 16, backgroundColor: 'rgba(255,255,255,0.7)', marginRight: 6, borderWidth: 1, borderColor: Colors.mist },
  chipActive: { backgroundColor: Colors.teal, borderColor: Colors.teal },
  chipText: { fontSize: FontSize.sm, color: Colors.navy },
  chipTextActive: { color: '#fff', fontWeight: '700' },
  row: { flexDirection: 'row', gap: 8 },
  rowButtons: { flexDirection: 'row', gap: 8, marginTop: 10, flexWrap: 'wrap' },
  fieldLabel: { fontSize: FontSize.sm, color: Colors.inkSoft, marginTop: 10, marginBottom: 4 },
  element: { borderTopWidth: 1, borderTopColor: Colors.mist, paddingTop: 10, marginTop: 10 },
  elButtons: { flexDirection: 'row', gap: 10, alignItems: 'center' },
  move: { fontSize: 18, color: Colors.teal, padding: 4 },
  remove: { fontSize: 16, color: Colors.danger, padding: 4 },
  toggles: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, marginTop: 6 },
  toggle: { flexDirection: 'row', alignItems: 'center', gap: 6, minHeight: 44 },
  box: { width: 20, height: 20, borderRadius: 5, borderWidth: 1, borderColor: Colors.mist, alignItems: 'center', justifyContent: 'center' },
  boxOn: { backgroundColor: Colors.teal, borderColor: Colors.teal },
  tick: { color: '#fff', fontSize: 12, fontWeight: '700' },
  toggleText: { fontSize: FontSize.sm, color: Colors.navy },
  checkRow: { borderTopWidth: 1, borderTopColor: Colors.mist, paddingTop: 8, marginTop: 8 },
  testLink: { color: Colors.teal, fontSize: FontSize.sm, marginTop: 4 },
  json: { fontFamily: 'monospace', fontSize: 11, color: Colors.navy },
});
