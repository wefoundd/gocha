import { Pressable, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import type { StatusAuthorRecord } from '../../api/client';
import { ProfileAvatar } from '../app/ProfileAvatar';
import { useLanguage } from '../../i18n/LanguageContext';
import { statusRingTone } from '../../status/statusLogic';
import { useGochaTheme } from '../../theme';
import { StatusRing } from './StatusRing';

type Props = {
  mine: StatusAuthorRecord | null;
  onOpenMine: () => void;
  onAdd: () => void;
};

const SIZE = 36;
const ADD = 16;

export function StatusHeaderButton({ mine, onOpenMine, onAdd }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const hasMine = (mine?.itemCount ?? 0) > 0;

  return (
    <Pressable
      onPress={hasMine ? onOpenMine : onAdd}
      accessibilityRole="button"
      accessibilityLabel={hasMine ? t('status.myStatus') : t('status.add')}
      style={styles.wrap}>
      <StatusRing tone={statusRingTone(hasMine, hasMine)} size={SIZE}>
        <ProfileAvatar
          avatarUrl={mine?.avatarUrl}
          displayName={mine?.displayName}
          userId={mine?.userId}
          size={SIZE}
        />
      </StatusRing>
      <Pressable
        onPress={(event) => {
          event.stopPropagation?.();
          onAdd();
        }}
        hitSlop={(theme.sizes.touch - ADD) / 2}
        accessibilityRole="button"
        accessibilityLabel={t('status.add')}
        style={[styles.add, { backgroundColor: theme.colors.primary, borderColor: theme.colors.background }]}>
        <Ionicons name="add" size={ADD - 4} color={theme.colors.onPrimary} />
      </Pressable>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  wrap: {
    width: SIZE,
    height: SIZE,
  },
  add: {
    position: 'absolute',
    end: -2,
    bottom: -2,
    width: ADD,
    height: ADD,
    borderRadius: ADD / 2,
    borderWidth: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
});
