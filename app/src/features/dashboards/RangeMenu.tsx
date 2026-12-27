import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { Icon } from '../../ui/Icon';
import { Modal } from '../../ui/Modal';

export type RangeOption<T extends string> = { value: T; label: string };

/** A small dropdown: the chosen option and a chevron; the list opens in a dialog (a 44 px touch target, works on phones and PCs). */
export function RangeMenu<T extends string>({ options, value, onChange, title }: {
  options: RangeOption<T>[]; value: T; onChange: (v: T) => void; title: string;
}) {
  const { theme } = useTheme();
  const [open, setOpen] = useState(false);
  const current = options.find((o) => o.value === value)?.label ?? '';
  return (
    <>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={`${title}: ${current}`}
        onPress={() => setOpen(true)}
        style={({ pressed }) => [styles.btn, { borderColor: theme.borderStrong, backgroundColor: theme.card }, pressed && { backgroundColor: theme.hover }]}
      >
        <Text style={[styles.text, { color: theme.text }]} numberOfLines={1}>{current}</Text>
        <Icon name="chevron-down" size={14} color={theme.textSoft} />
      </Pressable>
      <Modal visible={open} title={title} onClose={() => setOpen(false)}>
        <View>
          {options.map((o) => (
            <Pressable
              key={o.value}
              accessibilityRole="button"
              accessibilityState={{ selected: o.value === value }}
              onPress={() => { onChange(o.value); setOpen(false); }}
              style={styles.row}
            >
              <Text style={[styles.rowText, { color: o.value === value ? theme.link : theme.text }]}>{o.label}</Text>
              {o.value === value ? <Icon name="check" size={18} color={theme.link} /> : null}
            </Pressable>
          ))}
        </View>
      </Modal>
    </>
  );
}

const styles = StyleSheet.create({
  btn: { minHeight: 44, flexDirection: 'row', alignItems: 'center', gap: 8, paddingHorizontal: 12, borderRadius: Radius.control, borderWidth: 1, alignSelf: 'flex-start', maxWidth: '100%' },
  text: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, flexShrink: 1 },
  row: { minHeight: 48, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: 8, borderRadius: Radius.control },
  rowText: { fontSize: FontSize.base, fontFamily: Fonts.body },
});
