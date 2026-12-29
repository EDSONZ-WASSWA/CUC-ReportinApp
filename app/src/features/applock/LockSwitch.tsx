import { useEffect, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useAuth } from '../../lib/auth';
import { useTheme } from '../../lib/theme';
import { NeuToggle } from '../../ui/NeuToggle';
import { lockRequired } from './model';
import { isSwitchedOff, switchOff } from './store';

/** Profile: the app lock of this phone. On by default; an account that must use it cannot switch it off. */
export function LockSwitch() {
  const { user } = useAuth();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [off, setOff] = useState(false);
  const id = user?.id;
  useEffect(() => {
    if (id !== undefined) void isSwitchedOff(id).then(setOff);
  }, [id]);
  if (!user) return null;
  const required = lockRequired(user);
  return (
    <View>
      <View style={[styles.divider, { backgroundColor: theme.glassBorder }]} />
      <NeuToggle
        label={t('app_lock.switch_label')}
        hint={t(required ? 'app_lock.switch_required' : 'app_lock.switch_hint')}
        value={required || !off}
        disabled={required}
        onChange={(on) => { setOff(!on); void switchOff(user.id, !on); }}
      />
    </View>
  );
}

const styles = StyleSheet.create({ divider: { height: 1, marginVertical: 12 } });
