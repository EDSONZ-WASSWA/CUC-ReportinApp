import { router, useLocalSearchParams } from 'expo-router';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Pressable, StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize } from '../../../../constants/theme';
import { useTheme } from '../../../../lib/theme';
import { pollSubmission, useDraft, useRevisions, useSave, useSubmission } from '../../../../features/forms/api';
import { recalculate } from '../../../../features/forms/calc';
import { diffPaths, readPath, removePath, writePath } from '../../../../features/forms/paths';
import { FormRenderer } from '../../../../features/forms/renderer/FormRenderer';
import { label, type Answers, type SectionDef, type Submission } from '../../../../features/forms/types';
import { sectionProgress } from '../../../../features/forms/progress';
import { ApiError } from '../../../../lib/api';
import { mergeRemoteAnswers } from '../../../../offline/merge';
import { clearQueue, collapseQueue, enqueue, getQueue } from '../../../../offline/queue';
import { GlassCard } from '../../../../ui/GlassCard';
import { NeuButton } from '../../../../ui/NeuButton';
import { Screen } from '../../../../ui/Screen';
import { StatusBadge } from '../../../../ui/StatusBadge';
import { ErrorState, OfflineBanner, SkeletonBlock } from '../../../../ui/states';

type SyncState = 'idle' | 'saving' | 'saved' | 'failed' | 'offline';

/**
 * Fill screen — shared draft editor (spec 3, 9.9). Autosaves 1.5s after the last
 * edit sending only changed_paths + base_version; the server's recalculated
 * answers replace local values after each save.
 */
export default function FillScreen() {
  const params = useLocalSearchParams<{ id: string; form?: string; period?: string }>();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const isNew = params.id === 'new';
  const id = isNew ? null : Number(params.id);
  const { width } = useWindowDimensions();
  const wide = width >= 900;

  const { data: fetched, isLoading, error, refetch } = useSubmission(id);
  const draft = useDraft();
  const save = useSave();

  const [draftAnswers, setDraftAnswers] = useState<Answers | null>(null);
  // Ref mirror: flush() runs inside setTimeout with a stale closure, so it
  // must read the latest answers from a ref — state would lag the last edit.
  const answersRef = useRef<Answers | null>(null);
  const [naFlags, setNaFlags] = useState<Record<string, boolean>>({});
  const naFlagsRef = useRef<Record<string, boolean>>({});
  const baselineRef = useRef<Answers | null>(null); // last server copy — changed_paths are diffed against this
  const changedRef = useRef<string[]>([]);
  const naDirtyRef = useRef(false); // na_flags are save-level state, not answer paths
  const versionRef = useRef(0);
  const timerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const [sync, setSync] = useState<SyncState>('idle');
  const [savedAt, setSavedAt] = useState<Date | null>(null);
  const [sectionIdx, setSectionIdx] = useState(0);
  const [pendingCount, setPendingCount] = useState(0); // offline-queued paths
  const [updatedBy, setUpdatedBy] = useState<string | null>(null);
  const etagRef = useRef<string | null>(null);

  const submission: Submission | undefined = draft.data?.submission ?? fetched;
  const definition = submission?.definition;
  const editable = submission && (submission.status === 'draft' || submission.status === 'returned');

  // Seed local draft from the server copy once it arrives — offline-queued
  // edits (from a previous session) are applied on top so nothing is lost.
  useEffect(() => {
    if (!submission?.answers || baselineRef.current !== null || !id) return;
    void (async () => {
      const server = submission.answers!;
      const queue = await getQueue(id);
      if (queue.length > 0) {
        const { paths, values } = collapseQueue(queue);
        const merged: Answers = JSON.parse(JSON.stringify(server));
        for (const p of paths) {
          if (p in values) writePath(merged, p, values[p]);
          else removePath(merged, p);
        }
        changedRef.current = paths;
        setPendingCount(paths.length);
        setSync('offline');
        answersRef.current = merged;
        setDraftAnswers(merged);
      } else {
        answersRef.current = server;
        setDraftAnswers(server);
      }
      baselineRef.current = server;
      versionRef.current = submission.answers_version ?? 0;
    })();
  }, [submission?.answers, submission?.answers_version, id]);

  // "new?form=X&period=Y" → create/find the draft then deep-link to it.
  useEffect(() => {
    if (isNew && params.form && params.period && !draft.isPending && !draft.isSuccess) {
      draft.mutate(
        { formKey: params.form, periodId: Number(params.period) },
        { onSuccess: (d) => router.replace(`/(app)/forms/${d.submission.id}` as never) },
      );
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isNew, params.form, params.period]);

  const flush = useCallback(() => {
    const current = answersRef.current;
    if (!id || !current || (changedRef.current.length === 0 && !naDirtyRef.current)) return;
    const paths = [...new Set(changedRef.current)];
    setSync('saving');
    save.mutate(
      { id, answers: current, na_flags: naFlagsRef.current, changed_paths: paths, base_version: versionRef.current },
      {
        onSuccess: (d) => {
          const server = d.submission.answers ?? {};
          baselineRef.current = server;
          changedRef.current = [];
          naDirtyRef.current = false;
          versionRef.current = d.submission.answers_version ?? versionRef.current + 1;
          if (id) { void clearQueue(id); setPendingCount(0); }
          answersRef.current = server;
          setDraftAnswers(server); // server's recalculated values are authoritative
          setSync('saved');
          setSavedAt(new Date());
        },
        onError: (e) => {
          if (e instanceof ApiError && e.status === 0 && id) {
            // Offline — persist the pending paths so they replay on reconnect.
            const values: Record<string, unknown> = {};
            for (const p of paths) {
              const r = readPath(current, p);
              if (r.found) values[p] = r.value;
            }
            void enqueue(id, { paths, values, na_flags: naFlagsRef.current, base_version: versionRef.current })
              .then((q) => setPendingCount(collapseQueue(q).paths.length));
            setSync('offline');
          } else {
            setSync('failed');
          }
        },
      },
    );
  }, [id, save]);

  const scheduleSave = useCallback(() => {
    if (timerRef.current) clearTimeout(timerRef.current);
    timerRef.current = setTimeout(flush, 1500);
  }, [flush]);
  useEffect(() => () => { if (timerRef.current) clearTimeout(timerRef.current); }, []);

  // Shared-draft poll: every 15s + on window focus, If-None-Match → 304.
  // A newer server copy merges in under the user's pending paths; if we were
  // offline the pending changes flush straight back out on success.
  const poll = useCallback(async () => {
    if (!id || !editable || sync === 'saving') return;
    try {
      const res = await pollSubmission(id, etagRef.current);
      if (res.notModified) return;
      etagRef.current = res.etag;
      const remote = res.submission.answers ?? {};
      baselineRef.current = remote;
      versionRef.current = res.submission.answers_version ?? versionRef.current;
      const pending = changedRef.current;
      if (pending.length === 0) {
        answersRef.current = remote;
        setDraftAnswers(remote);
      } else {
        setDraftAnswers((cur) => {
          const merged = cur ? mergeRemoteAnswers(cur, remote, pending).merged : remote;
          answersRef.current = merged;
          return merged;
        });
        flush(); // connectivity is back — replay pending changes
      }
      if (res.submission.last_edit?.user_name) setUpdatedBy(res.submission.last_edit.user_name);
    } catch {
      // poll failure is silent — the next tick retries
    }
  }, [id, editable, sync, flush]);

  useEffect(() => {
    const t = setInterval(() => void poll(), 15_000);
    const onFocus = () => void poll();
    if (typeof window !== 'undefined') window.addEventListener('focus', onFocus);
    return () => {
      clearInterval(t);
      if (typeof window !== 'undefined') window.removeEventListener('focus', onFocus);
    };
  }, [poll]);

  const onChange = useCallback(
    (path: string, value: unknown) => {
      setDraftAnswers((current) => {
        const next: Answers = JSON.parse(JSON.stringify(current ?? {}));
        writePath(next, path, value);
        if (definition) recalculate(definition.sections, next); // instant feedback
        if (baselineRef.current) {
          changedRef.current = [...new Set([...changedRef.current, ...diffPaths(baselineRef.current, next)])];
        }
        answersRef.current = next;
        return next;
      });
      scheduleSave();
    },
    [definition, scheduleSave],
  );

  const onAddRow = useCallback(
    (sectionKey: string) => {
      setDraftAnswers((current) => {
        const next: Answers = JSON.parse(JSON.stringify(current ?? {}));
        const rows: unknown[] = Array.isArray(next[sectionKey]) ? [...next[sectionKey]] : [];
        rows.push({});
        next[sectionKey] = rows;
        if (baselineRef.current) {
          changedRef.current = [...new Set([...changedRef.current, ...diffPaths(baselineRef.current, next)])];
        }
        answersRef.current = next;
        return next;
      });
      scheduleSave();
    },
    [scheduleSave],
  );

  const onRemoveRow = useCallback(
    (sectionKey: string, index: number) => {
      setDraftAnswers((current) => {
        const next: Answers = JSON.parse(JSON.stringify(current ?? {}));
        const rows: unknown[] = Array.isArray(next[sectionKey]) ? [...next[sectionKey]] : [];
        rows.splice(index, 1);
        next[sectionKey] = rows;
        if (baselineRef.current) {
          changedRef.current = [...new Set([...changedRef.current, ...diffPaths(baselineRef.current, next)])];
        }
        answersRef.current = next;
        return next;
      });
      scheduleSave();
    },
    [scheduleSave],
  );

  const onToggleNa = useCallback(
    (_path: string, fieldKey: string) => {
      setNaFlags((f) => {
        const next = { ...f, [fieldKey]: !f[fieldKey] };
        naFlagsRef.current = next;
        return next;
      });
      naDirtyRef.current = true;
      scheduleSave();
    },
    [scheduleSave],
  );

  const sections = useMemo(
    () => (definition?.sections ?? []).filter((s) => !s.review_panel),
    [definition],
  );

  const { data: revisions } = useRevisions(id);
  const sendBackNote = useMemo(
    () => [...(revisions ?? [])].reverse().find((r) => r.action === 'return')?.note ?? null,
    [revisions],
  );

  if (isNew) {
    return (
      <Screen>
        {draft.isError ? (
          <ErrorState message={draft.error instanceof Error ? draft.error.message : t('fill.start_failed')} />
        ) : (
          <SkeletonBlock height={200} />
        )}
      </Screen>
    );
  }

  if (error) {
    return (
      <Screen>
        {error instanceof ApiError && error.status === 0 ? <OfflineBanner /> : (
          <ErrorState message={error.message} onRetry={() => void refetch()} />
        )}
      </Screen>
    );
  }
  if (isLoading || !submission || !definition || !draftAnswers) {
    return <Screen><SkeletonBlock height={200} /><SkeletonBlock height={200} /></Screen>;
  }

  const carryLocks = (draftAnswers._meta?.carry ?? {}) as Record<string, boolean>;
  const section = wide ? undefined : sections[Math.min(sectionIdx, sections.length - 1)];

  return (
    <Screen>
      <View style={styles.header}>
        <View style={{ flex: 1 }}>
          <Text style={[styles.title, { color: theme.text }]}>{label(submission.form.title)}</Text>
          <Text style={[styles.sub, { color: theme.textSoft }]}>
            {submission.period?.label} · {submission.district ?? submission.zone ?? ''} · {t('common.due', { date: submission.period?.due_on })}
          </Text>
        </View>
        <StatusBadge status={submission.display_status} />
      </View>

      {submission.status === 'returned' ? (
        <GlassCard style={styles.returnBanner}>
          <Text style={styles.returnTitle}>{t('fill.sent_back')}</Text>
          {sendBackNote ? <Text style={[styles.returnNote, { color: theme.text }]}>{sendBackNote}</Text> : null}
        </GlassCard>
      ) : null}

      <SyncIndicator state={sync} savedAt={savedAt} pending={pendingCount} updatedBy={updatedBy} onRetry={() => { setSync('idle'); flush(); }} />

      {!wide ? (
        <Stepper
          sections={sections}
          current={sectionIdx}
          onSelect={setSectionIdx}
          answers={draftAnswers}
        />
      ) : null}

      <GlassCard style={{ marginTop: 12 }}>
        <FormRenderer
          definition={definition}
          answers={draftAnswers}
          onChange={editable ? onChange : undefined}
          onAddRow={editable ? onAddRow : undefined}
          onRemoveRow={editable ? onRemoveRow : undefined}
          carryLocks={carryLocks}
          naFlags={naFlags}
          onToggleNa={editable ? onToggleNa : undefined}
          readOnly={!editable}
          onlySectionKey={section?.key}
        />
      </GlassCard>

      {!wide ? (
        <View style={styles.stepNav}>
          <NeuButton
            title={t('common.back')}
            variant="secondary"
            disabled={sectionIdx === 0}
            onPress={() => setSectionIdx((i) => Math.max(0, i - 1))}
          />
          {sectionIdx < sections.length - 1 ? (
            <NeuButton title={t('fill.next_section')} onPress={() => setSectionIdx((i) => i + 1)} />
          ) : (
            <NeuButton title={t('fill.preview_submit')} onPress={() => { flush(); router.push(`/(app)/forms/${id}/preview` as never); }} />
          )}
        </View>
      ) : (
        <View style={styles.stepNav}>
          <View />
          <NeuButton title={t('fill.preview_submit')} onPress={() => { flush(); router.push(`/(app)/forms/${id}/preview` as never); }} />
        </View>
      )}
    </Screen>
  );
}

function Stepper({
  sections, current, onSelect, answers,
}: { sections: SectionDef[]; current: number; onSelect: (i: number) => void; answers: Answers }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  return (
    <View style={styles.stepper}>
      {sections.map((s, i) => {
        const p = sectionProgress(s, answers[s.key]);
        return (
          <Pressable
            key={s.key}
            accessibilityRole="button"
            accessibilityLabel={t('fill.section_n', { n: i + 1 })}
            accessibilityState={{ selected: i === current }}
            onPress={() => onSelect(i)}
            style={[styles.step, { backgroundColor: theme.inputBg, borderColor: theme.glassBorder }, i === current && styles.stepActive]}
          >
            <Text style={[styles.stepText, { color: theme.textSoft }, i === current && styles.stepTextActive]} numberOfLines={1}>
              {i + 1}
            </Text>
            {p.done === p.total && p.total > 0 ? <Text style={styles.stepDone}>✓</Text> : null}
          </Pressable>
        );
      })}
    </View>
  );
}

function SyncIndicator({ state, savedAt, pending, updatedBy, onRetry }: {
  state: SyncState; savedAt: Date | null; pending: number; updatedBy: string | null; onRetry: () => void;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  if (state === 'idle' && !savedAt && !updatedBy) return null;
  const time = savedAt?.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
  const text = [styles.syncText, { color: theme.textSoft }];
  return (
    <View style={styles.sync}>
      {state === 'saving' ? <Text style={text}>{t('fill.saving')}</Text> : null}
      {state === 'saved' ? <Text style={text}>{t('fill.saved_at', { time })}</Text> : null}
      {state === 'offline' ? <Text style={[styles.syncText, { color: Colors.warning }]}>{t('fill.offline_pending', { count: pending })}</Text> : null}
      {state === 'failed' ? (
        <Pressable onPress={onRetry} accessibilityRole="button">
          <Text style={[styles.syncText, { color: Colors.danger }]}>{t('fill.not_saved_retry')}</Text>
        </Pressable>
      ) : null}
      {updatedBy ? <Text style={text}>{t('fill.updated_by', { name: updatedBy })}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', alignItems: 'flex-start', marginBottom: 12, gap: 12 },
  title: { fontSize: FontSize.lg, fontWeight: '800' },
  sub: { fontSize: FontSize.xs, marginTop: 2 },
  returnBanner: { borderColor: 'rgba(178,106,0,0.5)', marginBottom: 10 },
  returnTitle: { fontWeight: '800', color: Colors.warning, marginBottom: 4 },
  returnNote: { fontSize: FontSize.sm },
  sync: { minHeight: 22, alignItems: 'flex-end' },
  syncText: { fontSize: FontSize.xs, fontStyle: 'italic' },
  stepper: { flexDirection: 'row', gap: 6, flexWrap: 'wrap' },
  step: {
    width: 40,
    height: 40,
    borderRadius: 20,
    borderWidth: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
  stepActive: { backgroundColor: Colors.navy, borderColor: Colors.navy },
  stepText: { fontWeight: '700', fontSize: FontSize.sm },
  stepTextActive: { color: Colors.white },
  stepDone: { position: 'absolute', top: -4, right: -2, fontSize: 10, color: Colors.success, fontWeight: '800' },
  stepNav: { flexDirection: 'row', justifyContent: 'space-between', marginTop: 14, marginBottom: 30 },
});
