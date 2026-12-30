import { useEffect, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../../constants/theme';
import { ApiError } from '../../../lib/api';
import { useTheme } from '../../../lib/theme';
import { useOnline } from '../../../offline/net';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuCheckbox } from '../../../ui/NeuCheckbox';
import { NeuInput } from '../../../ui/NeuInput';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { fetchSimilarGivers, useAddGiver, useGiverNotice, useGivers } from './api';
import { matchGivers, type Giver, type GiverCellValue } from './model';
import { Line, Notice, useErrorText } from './parts';

/**
 * The church's matching givers as the treasurer types (L303.2), "Loose cash" and "New giver". Offline the names
 * already loaded in memory are offered; nothing about givers is stored on the device.
 */
export function GiverPickerDialog({ church, known, visible, onPick, onClose }: {
  church: number;
  /** Names held in memory (the list loaded when the cash book opened, and the rows of this report). */
  known: readonly Giver[];
  visible: boolean;
  onPick: (value: GiverCellValue) => void;
  onClose: () => void;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const online = useOnline();
  const [text, setText] = useState('');
  const [query, setQuery] = useState('');
  const [adding, setAdding] = useState(false);
  useEffect(() => {
    const id = setTimeout(() => setQuery(text.trim()), 250);
    return () => clearTimeout(id);
  }, [text]);
  const search = useGivers(church, { q: query }, visible && online && query.length >= 2);
  const found = online && query.length >= 2 && search.data ? search.data.data : matchGivers(query, known);
  const close = () => { setText(''); setQuery(''); setAdding(false); onClose(); };
  const pick = (value: GiverCellValue) => { onPick(value); close(); };
  const fromGiver = (g: Giver) => pick({ giver_id: g.id, name: g.name, gender: g.gender });

  return (
    <Modal visible={visible} title={adding ? t('p11.givers.new') : t('p11.givers.pick_title')} onClose={close}>
      {adding ? (
        <AddGiverForm church={church} initialName={text.trim()} onAdded={fromGiver} onUse={fromGiver} onCancel={() => setAdding(false)} />
      ) : (
        <View>
          <NeuInput label={t('p11.givers.search_label')} value={text} onChangeText={setText} autoCorrect={false} autoCapitalize="words" />
          {!online ? <Notice>{t('p11.givers.offline')}</Notice> : null}
          <ScrollView style={styles.results} keyboardShouldPersistTaps="handled">
            {found.map((g) => (
              <Pressable key={g.id} accessibilityRole="button" onPress={() => fromGiver(g)} style={[styles.option, { borderBottomColor: theme.border }]}>
                <Text style={[styles.name, { color: theme.text }]}>{g.name}</Text>
                <Text style={{ color: theme.textSoft }}>{t(`p11.givers.gender_${g.gender}`)}</Text>
              </Pressable>
            ))}
            <Pressable accessibilityRole="button" onPress={() => pick({ loose: true })} style={[styles.option, { borderBottomColor: theme.border }]}>
              <Text style={[styles.name, { color: theme.text }]}>{t('p11.givers.loose')}</Text>
              <Text style={{ color: theme.textSoft }}>{t('p11.givers.loose_hint')}</Text>
            </Pressable>
          </ScrollView>
          {query.length >= 2 && found.length === 0 && !search.isFetching ? <Line soft>{t('p11.givers.no_match')}</Line> : null}
          <NeuButton title={t('p11.givers.new')} variant="secondary" disabled={!online} onPress={() => setAdding(true)} />
        </View>
      )}
    </Modal>
  );
}

/** "New giver" (L303.2, D47): similar names first, then the notice read to the giver and their consent. */
export function AddGiverForm({ church, initialName, onAdded, onUse, onCancel }: {
  church: number; initialName: string; onAdded: (g: Giver) => void; onUse?: (g: Giver) => void; onCancel: () => void;
}) {
  const { t, i18n } = useTranslation();
  const errorText = useErrorText();
  const notice = useGiverNotice(i18n.language);
  const add = useAddGiver(church);
  const [name, setName] = useState(initialName);
  const [gender, setGender] = useState<'M' | 'F' | null>(null);
  const [informed, setInformed] = useState(false);
  const [similar, setSimilar] = useState<Giver[] | null>(null);
  const [seen, setSeen] = useState(false);

  const save = async (similarSeen: boolean) => {
    if (!gender || !notice.data) return;
    if (!similarSeen) {
      const near = await fetchSimilarGivers(church, name.trim()).catch(() => null);
      if (near && near.length > 0) { setSimilar(near); return; }
    }
    add.mutate(
      { name: name.trim(), gender, notice_version: notice.data.version, informed: true, similar_seen: similarSeen },
      {
        onSuccess: (d) => onAdded(d.giver),
        onError: (e) => {
          if (e instanceof ApiError && e.code === 'similar_givers') setSimilar((e.details as { similar?: Giver[] } | undefined)?.similar ?? []);
          // The notice changed while it was open: read the new one and ask again.
          if (e instanceof ApiError && e.code === 'notice_outdated') { setInformed(false); void notice.refetch(); }
        },
      },
    );
  };

  if (similar && !seen) {
    return (
      <View testID="similar-givers">
        <Line strong>{t('p11.givers.similar_title')}</Line>
        {similar.map((g) => (
          <View key={g.id} style={styles.similar}>
            <Line>{`${g.name} (${t(`p11.givers.gender_${g.gender}`)})`}</Line>
            {onUse ? <NeuButton title={t('p11.givers.use_this')} size="sm" variant="secondary" onPress={() => onUse(g)} /> : null}
          </View>
        ))}
        <NeuButton title={t('p11.givers.add_anyway')} onPress={() => { setSeen(true); void save(true); }} />
        <NeuButton title={t('common.cancel')} variant="ghost" onPress={onCancel} />
      </View>
    );
  }

  const failed = add.error && !(add.error instanceof ApiError && add.error.code === 'similar_givers');
  return (
    <View>
      <NeuInput label={t('common.name')} value={name} onChangeText={setName} autoCapitalize="words" autoCorrect={false} />
      <Line soft>{t('p11.givers.gender')}</Line>
      <SegmentedControl
        accessibilityLabel={t('p11.givers.gender')}
        value={gender}
        onChange={(v) => setGender(v as 'M' | 'F')}
        options={[{ value: 'F', label: t('p11.givers.gender_F') }, { value: 'M', label: t('p11.givers.gender_M') }]}
      />
      {notice.data ? (
        <View testID="giver-notice" style={styles.notice}>
          <Line strong>{t('p11.givers.notice_title')}</Line>
          <Line>{notice.data.text}</Line>
        </View>
      ) : notice.isError ? <Line>{errorText(notice.error)}</Line> : null}
      <NeuCheckbox label={t('p11.givers.informed')} value={informed} onChange={setInformed} />
      {failed ? <Line>{errorText(add.error)}</Line> : null}
      <NeuButton title={t('p11.givers.add')} loading={add.isPending} disabled={name.trim().length < 2 || !gender || !informed || !notice.data} onPress={() => void save(false)} />
      <NeuButton title={t('common.cancel')} variant="ghost" onPress={onCancel} />
    </View>
  );
}

const styles = StyleSheet.create({
  results: { maxHeight: 280, marginBottom: 8 },
  option: { minHeight: 48, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10, borderBottomWidth: StyleSheet.hairlineWidth, paddingVertical: 6 },
  name: { fontSize: FontSize.base, fontFamily: Fonts.bodySemi, flexShrink: 1 },
  similar: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10, marginBottom: 6 },
  notice: { marginVertical: 10 },
});
