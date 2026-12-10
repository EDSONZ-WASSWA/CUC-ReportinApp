import { Link, useRouter } from 'expo-router';
import { useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize } from '../../../../constants/theme';
import {
  useCreateForm,
  useDesignForms,
  useTemplates,
  type DesignFormSummary,
} from '../../../../features/builder/api';
import { useAuth } from '../../../../lib/auth';
import { GlassCard } from '../../../../ui/GlassCard';
import { Modal } from '../../../../ui/Modal';
import { NeuButton } from '../../../../ui/NeuButton';
import { NeuInput } from '../../../../ui/NeuInput';
import { Screen } from '../../../../ui/Screen';
import { SegmentedControl } from '../../../../ui/SegmentedControl';
import { EmptyState, ErrorState, SkeletonBlock } from '../../../../ui/states';

/** Form builder — forms the signed-in designer may edit, with New form from template. */
export default function DesignForms() {
  const { can } = useAuth();
  const router = useRouter();
  const forms = useDesignForms();
  const templates = useTemplates();
  const create = useCreateForm();
  const [creating, setCreating] = useState(false);
  const [form, setForm] = useState({ key: '', title: '', cycle: 'quarterly', template: 'starter_departmental_q' });
  const [error, setError] = useState<string | null>(null);

  if (!can('forms.design.any') && !can('forms.design.own')) {
    return (
      <Screen>
        <EmptyState title="No access" hint="You need a form-design permission to use the builder." />
      </Screen>
    );
  }

  const open = () => {
    setCreating(true);
    setError(null);
  };

  const submit = async () => {
    setError(null);
    try {
      const detail = await create.mutateAsync({
        key: form.key.trim(),
        title: form.title.trim(),
        cycle: form.cycle,
        subject_level: 'district',
        template: form.template === 'blank' ? undefined : form.template,
      });
      setCreating(false);
      router.push(`/(app)/admin/forms/${detail.key}` as never);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not create the form');
    }
  };

  return (
    <Screen>
      <View style={styles.header}>
        <Text style={styles.title}>Form builder</Text>
        <NeuButton title="New form" onPress={open} />
      </View>
      {forms.isLoading ? <SkeletonBlock lines={4} /> : null}
      {forms.isError ? <ErrorState message="Could not load forms" onRetry={() => forms.refetch()} /> : null}
      {forms.data?.length === 0 ? <EmptyState title="No forms you may design" /> : null}
      {forms.data?.map((f: DesignFormSummary) => (
        <Link key={f.key} href={`/(app)/admin/forms/${f.key}` as never} asChild>
          <Pressable accessibilityRole="button">
            <GlassCard style={styles.card}>
              <View style={styles.cardRow}>
                <View style={{ flex: 1 }}>
                  <Text style={styles.name}>{f.name}</Text>
                  <Text style={styles.hint}>
                    {f.key} · {f.cycle} · {f.department ?? 'Conference-wide'}
                  </Text>
                </View>
                <View style={styles.badges}>
                  {f.draft_version ? <Text style={styles.draftBadge}>draft v{f.draft_version}</Text> : null}
                  <Text style={styles.versionBadge}>
                    {f.published_version ? `v${f.published_version}` : 'unpublished'}
                  </Text>
                </View>
              </View>
            </GlassCard>
          </Pressable>
        </Link>
      ))}

      <Modal visible={creating} onClose={() => setCreating(false)} title="New form">
        <ScrollView>
          <NeuInput label="Key (a-z, 0-9, _)" value={form.key} onChangeText={(key) => setForm({ ...form, key })} autoCapitalize="none" />
          <NeuInput label="Title (English)" value={form.title} onChangeText={(title) => setForm({ ...form, title })} />
          <Text style={styles.fieldLabel}>Cycle</Text>
          <SegmentedControl
            options={[
              { value: 'monthly', label: 'Monthly' },
              { value: 'quarterly', label: 'Quarterly' },
              { value: 'biannual', label: 'Biannual' },
            ]}
            value={form.cycle}
            onChange={(cycle) => setForm({ ...form, cycle })}
          />
          <Text style={styles.fieldLabel}>Start from</Text>
          <SegmentedControl
            options={[
              { value: 'starter_departmental_q', label: 'Starter template' },
              { value: 'blank', label: 'Blank' },
            ]}
            value={form.template}
            onChange={(template) => setForm({ ...form, template })}
          />
          {templates.data?.length ? (
            <Text style={styles.hint}>{templates.data.find((t) => t.key === form.template)?.description}</Text>
          ) : null}
          {error ? <Text style={styles.error}>{error}</Text> : null}
          <NeuButton title="Create form" onPress={submit} loading={create.isPending} disabled={!form.key.trim() || !form.title.trim()} />
        </ScrollView>
      </Modal>
    </Screen>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 12 },
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy },
  card: { marginBottom: 10 },
  cardRow: { flexDirection: 'row', alignItems: 'center' },
  name: { fontSize: FontSize.base, fontWeight: '700', color: Colors.navy },
  hint: { fontSize: FontSize.sm, color: Colors.inkSoft, marginTop: 2 },
  badges: { alignItems: 'flex-end', gap: 4 },
  draftBadge: { fontSize: FontSize.xs, color: Colors.teal, fontWeight: '700' },
  versionBadge: { fontSize: FontSize.xs, color: Colors.inkSoft },
  fieldLabel: { fontSize: FontSize.sm, color: Colors.inkSoft, marginTop: 12, marginBottom: 6 },
  error: { color: Colors.danger, marginVertical: 8 },
});
