import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useConfig } from '../../lib/ConfigProvider';
import { copyText } from '../../lib/copy';
import { saveText } from '../../lib/saveText';
import { useTheme } from '../../lib/theme';
import { InlineMessage } from '../../ui/InlineMessage';
import { NeuButton } from '../../ui/NeuButton';
import { NeuCheckbox } from '../../ui/NeuCheckbox';

/** The recovery codes, shown once (L238.1): copy, save, and "I have saved them" before going on. */
export function RecoveryCodes({ codes, onDone, busy }: { codes: string[]; onDone: () => void; busy?: boolean }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { appName } = useConfig();
  const [saved, setSaved] = useState(false);
  const [note, setNote] = useState<{ kind: 'ok' | 'error'; text: string } | null>(null);

  const copy = async () => {
    const ok = await copyText(codes.join('\n'));
    setNote(ok ? { kind: 'ok', text: t('second_step.copied') } : { kind: 'error', text: t('second_step.copy_failed') });
  };
  const save = async () => {
    const file = `${t('second_step.codes_heading', { app: appName })}\n\n${codes.join('\n')}\n`;
    const ok = await saveText('recovery-codes.txt', file).catch(() => false);
    setNote(ok ? null : { kind: 'error', text: t('second_step.save_failed') });
  };

  return (
    <View>
      <Text style={[styles.body, { color: theme.text }]}>{t('second_step.codes_body')}</Text>
      <View style={[styles.codes, { backgroundColor: theme.inputBg, borderColor: theme.border }]}>
        {codes.map((code) => (
          <Text key={code} selectable style={[styles.code, { color: theme.text }]}>{code}</Text>
        ))}
      </View>
      <Text style={[styles.hint, { color: theme.textSoft }]}>{t('second_step.codes_once')}</Text>
      <View style={styles.row}>
        <NeuButton title={t('second_step.copy_codes')} variant="secondary" onPress={() => void copy()} />
        <NeuButton title={t('second_step.save_codes')} variant="secondary" onPress={() => void save()} />
      </View>
      {note ? <InlineMessage kind={note.kind}>{note.text}</InlineMessage> : null}
      <NeuCheckbox label={t('second_step.saved_tick')} value={saved} onChange={setSaved} />
      <NeuButton title={t('common.continue')} disabled={!saved} loading={busy} onPress={onDone} fullWidth />
    </View>
  );
}

const styles = StyleSheet.create({
  body: { fontFamily: Fonts.body, fontSize: FontSize.sm, lineHeight: 20, marginBottom: 12 },
  codes: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'center', borderWidth: 1, borderRadius: Radius.control, padding: 8 },
  code: { width: '50%', minWidth: 130, textAlign: 'center', paddingVertical: 4, fontFamily: Fonts.bodyBold, fontSize: FontSize.base, letterSpacing: 1 },
  hint: { fontFamily: Fonts.body, fontSize: FontSize.xs, marginTop: 8 },
  row: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 4 },
});
