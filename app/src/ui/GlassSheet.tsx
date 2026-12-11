import type { ReactNode } from 'react';
import { Modal, Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../constants/theme';
import { useTheme } from '../lib/theme';
import { GlassCard } from './GlassCard';

type Props = {
  visible: boolean;
  title: string;
  onClose: () => void;
  children: ReactNode;
};

/** Bottom-anchored glass sheet (spec 7.3) for pickers and quick actions on phones. */
export function GlassSheet({ visible, title, onClose, children }: Props) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <Pressable style={styles.backdrop} onPress={onClose} accessibilityRole="button" accessibilityLabel={t('common.close')}>
        <Pressable onPress={(e) => e.stopPropagation()} style={styles.sheetWrap}>
          <GlassCard style={styles.sheet}>
            <View style={styles.handle} />
            <Text style={[styles.title, { color: theme.text }]}>{title}</Text>
            {children}
          </GlassCard>
        </Pressable>
      </Pressable>
    </Modal>
  );
}

const styles = StyleSheet.create({
  backdrop: { flex: 1, backgroundColor: 'rgba(11,31,51,0.4)', justifyContent: 'flex-end' },
  sheetWrap: { width: '100%' },
  sheet: { borderBottomLeftRadius: 0, borderBottomRightRadius: 0, paddingTop: 12 },
  handle: {
    alignSelf: 'center',
    width: 44,
    height: 5,
    borderRadius: Radius.pill,
    backgroundColor: 'rgba(0,51,101,0.25)',
    marginBottom: 10,
  },
  title: { fontSize: FontSize.lg, fontFamily: Fonts.heading, marginBottom: 12 },
});
