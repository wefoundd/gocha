import { type ReactNode } from 'react';
import { ActivityIndicator, Pressable, ScrollView, Text, View, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { Avatar } from '../app/Avatar';
import { SectionLabel } from '../app/SectionLabel';
import { EmptyState } from '../ui/EmptyState';
import { useIsRtl } from '../ui/internal';
import { SwipeableChatListItem } from './SwipeableChatListItem';
import type { ChatRecord } from '../../chat/types';
import type {
  FoundMessage,
  GlobalSearchContactResult,
  GlobalSearchMessageResult,
  PublicUserProfile,
} from '../../api/client';
import { FoundMessageCard } from './FoundMessageCard';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { formatShortMonthDay } from '../../utils/formatDateTime';

type Props = {
  query: string;
  conversations: ChatRecord[];
  contacts: GlobalSearchContactResult[];
  localContacts: ChatRecord[];
  messages: GlobalSearchMessageResult[];
  people: PublicUserProfile[];
  loading: boolean;
  startingChatUserId: number | null;
  onOpenChat: (chatId: string) => void;
  onOpenContact: (conversationId: number) => void;
  onOpenMessage: (conversationId: number) => void;
  onStartChatWithPerson: (profile: PublicUserProfile) => void;
  onLongPressChat: (chat: ChatRecord) => void;
  /** 4-08 Find it section; absent while Find it is off, and plain search is unchanged. */
  findIt?: FindItSectionProps;
};

export type FindItSectionProps = {
  state: 'idle' | 'loading' | 'done' | 'error';
  results: FoundMessage[];
  onSearch: () => void;
  onAsk: () => void;
  onOpen: (found: FoundMessage) => void;
};

/** Find it (4-08): search the chats by meaning on request, or hand the question to Gocha AI. */
function FindItSection({ query, findIt }: { query: string; findIt: FindItSectionProps }) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const { t } = useLanguage();
  const rtl = useIsRtl();
  const font = { fontFamily: theme.typography.sans };
  const actionRow = (label: string, icon: 'search-outline' | 'sparkles-outline', onPress: () => void, divider: boolean) => (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      style={({ pressed }) => [
        styles.row,
        {
          gap: spacing.md,
          paddingHorizontal: spacing.lg,
          paddingVertical: spacing.sm,
          minHeight: sizes.touch + spacing.xs,
          borderBottomWidth: divider ? StyleSheet.hairlineWidth : 0,
          borderBottomColor: colors.border,
          backgroundColor: pressed ? colors.surfaceAlt : 'transparent',
        },
      ]}>
      <Ionicons name={icon} size={sizes.icon} color={colors.primaryText} />
      <Text numberOfLines={2} style={[theme.text.body, font, styles.flex, { color: colors.primaryText, fontWeight: '600' }]}>
        {label}
      </Text>
      <Ionicons name={rtl ? 'chevron-back' : 'chevron-forward'} size={sizes.icon - 4} color={colors.textSecondary} />
    </Pressable>
  );

  return (
    <SearchSection title={t('findIt.section')} subtitle={t('findIt.sectionHint')}>
      {findIt.results.map((found, index) => (
        <FoundMessageCard
          key={found.messageId}
          found={found}
          divider
          onPress={() => findIt.onOpen(found)}
        />
      ))}
      {findIt.state === 'loading' ? (
        <View style={{ paddingVertical: spacing.md }} accessibilityLabel={t('common.loading')}>
          <ActivityIndicator color={colors.primaryText} />
        </View>
      ) : null}
      {findIt.state === 'done' && findIt.results.length === 0 ? (
        <Text style={[theme.text.caption, font, { color: colors.textSecondary, padding: spacing.lg }]}>{t('findIt.none')}</Text>
      ) : null}
      {findIt.state === 'error' ? (
        <Text style={[theme.text.caption, font, { color: colors.textSecondary, padding: spacing.lg }]}>{t('findIt.unavailable')}</Text>
      ) : null}
      {findIt.state === 'idle' || findIt.state === 'error'
        ? actionRow(t('findIt.search').replace('{query}', query.trim()), 'search-outline', findIt.onSearch, true)
        : null}
      {actionRow(t('findIt.ask'), 'sparkles-outline', findIt.onAsk, false)}
    </SearchSection>
  );
}

function SearchSection({
  title,
  subtitle,
  children,
}: {
  title: string;
  subtitle?: string;
  children: ReactNode;
}) {
  const { theme } = useGochaTheme();
  const { colors, spacing, radii } = theme;

  return (
    <View style={{ marginBottom: spacing.xl, paddingHorizontal: spacing.lg }}>
      <SectionLabel>{title}</SectionLabel>
      <View
        style={[
          styles.sectionBody,
          { backgroundColor: colors.surface, borderColor: colors.border, borderRadius: radii.card },
        ]}>
        {children}
      </View>
      {subtitle ? (
        <Text
          style={[
            theme.text.caption,
            {
              color: colors.textSecondary,
              fontFamily: theme.typography.sans,
              marginTop: spacing.sm,
              paddingHorizontal: spacing.xs,
            },
          ]}>
          {subtitle}
        </Text>
      ) : null}
    </View>
  );
}

function ContactRow({
  displayName,
  username,
  onPress,
  trailing,
}: {
  displayName: string;
  username?: string | null;
  onPress: () => void;
  trailing?: ReactNode;
}) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const rtl = useIsRtl();
  const font = { fontFamily: theme.typography.sans };

  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      accessibilityLabel={[displayName, username?.trim() ? `@${username.trim()}` : null].filter(Boolean).join(', ')}
      style={({ pressed }) => [
        styles.row,
        {
          gap: spacing.md,
          paddingHorizontal: spacing.lg,
          paddingVertical: spacing.sm,
          minHeight: sizes.touch + spacing.md,
          borderBottomColor: colors.border,
          backgroundColor: pressed ? colors.surfaceAlt : 'transparent',
        },
      ]}>
      <Avatar label={displayName.slice(0, 2).toUpperCase()} size={sizes.avatarMd} />
      <View style={styles.flex}>
        <Text numberOfLines={1} style={[theme.text.body, font, { color: colors.text, fontWeight: '600' }]}>
          {displayName}
        </Text>
        {username?.trim() ? (
          <Text numberOfLines={1} style={[theme.text.caption, font, { color: colors.textSecondary }]}>
            @{username.trim()}
          </Text>
        ) : null}
      </View>
      {trailing ?? (
        <Ionicons
          name={rtl ? 'chevron-back' : 'chevron-forward'}
          size={sizes.icon}
          color={colors.textSecondary}
        />
      )}
    </Pressable>
  );
}

function MessageResultRow({
  message,
  onPress,
}: {
  message: GlobalSearchMessageResult;
  onPress: () => void;
}) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const { t } = useLanguage();
  const font = { fontFamily: theme.typography.sans };
  const sentLabel = message.sentAt ? formatShortMonthDay(new Date(message.sentAt)) : '';

  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      style={({ pressed }) => [
        styles.row,
        styles.messageRow,
        {
          gap: spacing.md,
          paddingHorizontal: spacing.lg,
          paddingVertical: spacing.md,
          borderBottomColor: colors.border,
          backgroundColor: pressed ? colors.surfaceAlt : 'transparent',
        },
      ]}>
      <View
        style={[
          styles.messageIcon,
          {
            width: sizes.avatarMd,
            height: sizes.avatarMd,
            borderRadius: radii.control,
            backgroundColor: colors.primarySoft,
          },
        ]}>
        <Ionicons name="chatbubble-outline" size={sizes.icon - 2} color={colors.primaryText} />
      </View>
      <View style={[styles.flex, { gap: spacing.xs / 2 }]}>
        <View style={[styles.messageMeta, { gap: spacing.sm }]}>
          <Text
            numberOfLines={1}
            style={[theme.text.body, font, styles.flex, { color: colors.text, fontWeight: '600' }]}>
            {message.conversationName}
          </Text>
          {sentLabel ? (
            <Text style={[theme.text.small, font, { color: colors.textSecondary, fontWeight: '400' }]}>
              {sentLabel}
            </Text>
          ) : null}
        </View>
        <Text numberOfLines={2} style={[theme.text.caption, font, { color: colors.textSecondary }]}>
          {message.isOutgoing ? `${t('chats.search.you')} ` : ''}
          {message.text}
        </Text>
      </View>
    </Pressable>
  );
}

export function GlobalSearchResults({
  query,
  conversations,
  contacts,
  localContacts,
  messages,
  people,
  loading,
  startingChatUserId,
  onOpenChat,
  onOpenContact,
  onOpenMessage,
  onStartChatWithPerson,
  onLongPressChat,
  findIt,
}: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing } = theme;
  const { t } = useLanguage();
  const trimmed = query.trim();
  const hasLocalResults = conversations.length > 0 || localContacts.length > 0;
  const hasRemoteResults = contacts.length > 0 || messages.length > 0 || people.length > 0;
  const showRemoteLoading = loading && trimmed.length >= 2;

  if (!trimmed) {
    return null;
  }

  const showFindIt = Boolean(findIt) && trimmed.length >= 2;

  if (!hasLocalResults && !hasRemoteResults && !showRemoteLoading && !showFindIt) {
    return (
      <EmptyState
        icon="search-outline"
        title={trimmed.length < 2 ? t('chats.search.keepTyping') : t('chats.search.noMatches')}
        message={trimmed.length < 2 ? undefined : t('chats.search.noMatchesHint')}
      />
    );
  }

  const remoteContactIds = new Set(contacts.map((contact) => String(contact.conversationId)));
  const visibleLocalContacts = localContacts.filter(
    (chat) => !remoteContactIds.has(chat.id),
  );
  const visibleRemoteContacts = contacts.filter(
    (contact) => !conversations.some((chat) => chat.id === String(contact.conversationId)),
  );

  return (
    <ScrollView
      style={{ flex: 1, backgroundColor: colors.background }}
      contentContainerStyle={{ paddingTop: spacing.sm, paddingBottom: spacing.xl }}
      keyboardShouldPersistTaps="handled">
      {conversations.length > 0 ? (
        <SearchSection title={t('chats.search.conversations')}>
          {conversations.map((chat, index) => (
            <SwipeableChatListItem
              key={chat.id}
              chat={chat}
              selected={false}
              divider={index < conversations.length - 1}
              onPress={() => onOpenChat(chat.id)}
              onLongPress={() => onLongPressChat(chat)}
            />
          ))}
        </SearchSection>
      ) : null}

      {visibleLocalContacts.length > 0 || visibleRemoteContacts.length > 0 ? (
        <SearchSection title={t('chats.search.contacts')} subtitle={t('chats.search.contactsHint')}>
          {visibleLocalContacts.map((chat) => (
            <ContactRow
              key={chat.id}
              displayName={chat.name}
              onPress={() => onOpenChat(chat.id)}
            />
          ))}
          {visibleRemoteContacts.map((contact) => (
            <ContactRow
              key={`remote-${contact.conversationId}`}
              displayName={contact.displayName}
              username={contact.username}
              onPress={() => onOpenContact(contact.conversationId)}
            />
          ))}
        </SearchSection>
      ) : null}

      {messages.length > 0 ? (
        <SearchSection title={t('chats.search.messages')} subtitle={t('chats.search.messagesHint')}>
          {messages.map((message) => (
            <MessageResultRow
              key={message.id}
              message={message}
              onPress={() => onOpenMessage(message.conversationId)}
            />
          ))}
        </SearchSection>
      ) : null}

      {showFindIt && findIt ? <FindItSection query={trimmed} findIt={findIt} /> : null}

      {showRemoteLoading ? (
        <View style={{ paddingVertical: spacing.lg }} accessibilityLabel={t('common.loading')}>
          <ActivityIndicator color={colors.primaryText} />
        </View>
      ) : null}

      {people.length > 0 ? (
        <SearchSection title={t('chats.search.people')} subtitle={t('chats.search.peopleHint')}>
          {people.map((person) => (
            <ContactRow
              key={person.id}
              displayName={person.displayName}
              username={person.username}
              onPress={() => onStartChatWithPerson(person)}
              trailing={
                startingChatUserId === person.id ? (
                  <ActivityIndicator color={colors.primaryText} />
                ) : (
                  <Ionicons name="person-add-outline" size={theme.sizes.icon} color={colors.primaryText} />
                )
              }
            />
          ))}
        </SearchSection>
      ) : null}
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1, minWidth: 0 },
  sectionBody: {
    borderWidth: StyleSheet.hairlineWidth,
    overflow: 'hidden',
  },
  row: {
    alignItems: 'center',
    flexDirection: 'row',
    borderBottomWidth: StyleSheet.hairlineWidth,
  },
  messageRow: {
    alignItems: 'flex-start',
  },
  messageIcon: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  messageMeta: {
    alignItems: 'center',
    flexDirection: 'row',
  },
});
