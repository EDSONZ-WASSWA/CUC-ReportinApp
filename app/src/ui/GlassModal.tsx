import type { ReactNode } from 'react';
import { Modal, Pressable, StyleSheet, Text } from 'react-native';

import { FontSize, Fonts } from '../constants/theme';
import { useTheme } from '../lib/theme';
import { GlassCard } from './GlassCard';

type Props = {
  visible: boolean;
  title: string;
  onClose: () => void;
  children: ReactNode;
};

/** Centred glass dialog (spec 7.3/7.7) — the themed Modal used for confirmations. */
export function GlassModal({ visible, title, onClose, children }: Props) {
  const { theme } = useTheme();
  return (
    <Modal visible={visible} transparent animationType="fade" onRequestClose={onClose}>
      <Pressable style={styles.backdrop} onPress={onClose} accessibilityRole="button" accessibilityLabel={title}>
        <Pressable onPress={(e) => e.stopPropagation()} style={styles.cardWrap}>
          <GlassCard>
            <Text style={[styles.title, { color: theme.text }]}>{title}</Text>
            {children}
          </GlassCard>
        </Pressable>
      </Pressable>
    </Modal>
  );
}

const styles = StyleSheet.create({
  backdrop: {
    flex: 1,
    backgroundColor: 'rgba(11,31,51,0.4)',
    alignItems: 'center',
    justifyContent: 'center',
    padding: 20,
  },
  cardWrap: { width: '100%', maxWidth: 480 },
  title: { fontSize: FontSize.lg, fontFamily: Fonts.heading, marginBottom: 12 },
});
