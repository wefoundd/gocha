import { ChatListItem } from './ChatListItem';
import { SwipeableRow, swipeIconFor, swipeLabelKeyFor } from './SwipeableRow';
import { useChat } from '../../chat/ChatContext';
import type { ChatRecord } from '../../chat/types';
import { useLanguage } from '../../i18n/LanguageContext';

type Props = {
  chat: ChatRecord;
  selected?: boolean;
  onPress: () => void;
  onLongPress: () => void;
  onAvatarPress?: () => void;
  divider?: boolean;
};

export function SwipeableChatListItem({
  chat,
  selected,
  onPress,
  onLongPress,
  onAvatarPress,
  divider,
}: Props) {
  const { preferences, applySwipeAction } = useChat();
  const { t } = useLanguage();

  return (
    <SwipeableRow
      rightLabel={t(swipeLabelKeyFor(preferences.swipeRight))}
      leftLabel={t(swipeLabelKeyFor(preferences.swipeLeft))}
      rightIcon={swipeIconFor(preferences.swipeRight)}
      leftIcon={swipeIconFor(preferences.swipeLeft)}
      onSwipeRight={() => applySwipeAction(chat.id, preferences.swipeRight)}
      onSwipeLeft={() => applySwipeAction(chat.id, preferences.swipeLeft)}>
      <ChatListItem
        chat={chat}
        selected={selected}
        onPress={onPress}
        onLongPress={onLongPress}
        onAvatarPress={onAvatarPress}
        divider={divider}
      />
    </SwipeableRow>
  );
}
