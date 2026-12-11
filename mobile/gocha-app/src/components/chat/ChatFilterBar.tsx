import { ScrollView, View } from 'react-native';

import { useChat } from '../../chat/ChatContext';
import type { ChatFilterId } from '../../chat/types';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Chip } from '../ui/Chip';

type Props = {
  onManageLists?: () => void;
  onOpenHidden?: () => void;
};

export function ChatFilterBar({ onManageLists, onOpenHidden }: Props) {
  const { theme } = useGochaTheme();
  const { spacing } = theme;
  const { t } = useLanguage();
  const {
    activeFilter,
    setActiveFilter,
    lists,
    labels,
    preferences,
    archivedChats,
    hiddenChats,
  } = useChat();

  const filters: { id: ChatFilterId | string; label: string }[] = [
    { id: 'all', label: t('chats.filter.all') },
    { id: 'unread', label: t('chats.filter.unread') },
    { id: 'groups', label: t('chats.filter.groups') },
    { id: 'favorites', label: t('chats.filter.favorites') },
    ...lists.map((list) => ({ id: `list:${list.id}`, label: list.name })),
    ...(preferences.labelsEnabled
      ? labels.map((label) => ({ id: `label:${label.id}`, label: label.name }))
      : []),
    ...(archivedChats.length > 0 ? [{ id: 'archived', label: t('chats.filter.archived') }] : []),
    ...(hiddenChats.length > 0 ? [{ id: 'hidden', label: t('chats.filter.hidden') }] : []),
  ];

  return (
    <View style={{ paddingBottom: spacing.sm }}>
      <ScrollView
        horizontal
        showsHorizontalScrollIndicator={false}
        contentContainerStyle={{
          gap: spacing.sm,
          alignItems: 'center',
          paddingHorizontal: spacing.lg,
          paddingVertical: spacing.xs,
        }}>
        {filters.map((filter) => (
          <Chip
            key={filter.id}
            label={filter.label}
            selected={activeFilter === filter.id}
            onPress={() => {
              if (filter.id === 'hidden') {
                onOpenHidden?.();
                return;
              }
              setActiveFilter(filter.id);
            }}
            onLongPress={
              filter.id.startsWith('list:') ? () => onManageLists?.() : undefined
            }
          />
        ))}
        {onManageLists ? (
          <Chip icon="add" label={t('chats.filter.addList')} onPress={onManageLists} />
        ) : null}
      </ScrollView>
    </View>
  );
}
