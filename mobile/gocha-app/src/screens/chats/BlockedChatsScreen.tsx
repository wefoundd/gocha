import { FlatList, StyleSheet, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';

import { ScreenContainer } from '../../components/app';
import { ChatListItem } from '../../components/chat';
import { Button, EmptyState, ScreenHeader } from '../../components/ui';
import { useChat } from '../../chat/ChatContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

export function BlockedChatsScreen() {
  const navigation = useNavigation();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { blockedChats, unblockChat } = useChat();

  return (
    <ScreenContainer>
      <ScreenHeader title={t('blocked.title')} onBack={() => navigation.goBack()} backLabel={t('common.back')} />
      <FlatList
        data={blockedChats}
        keyExtractor={(item) => item.id}
        contentContainerStyle={blockedChats.length === 0 ? { flexGrow: 1 } : undefined}
        ListEmptyComponent={<EmptyState icon="ban-outline" title={t('blocked.empty')} />}
        renderItem={({ item }) => (
          <View style={{ borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: theme.colors.border }}>
            <ChatListItem chat={item} onPress={() => {}} />
            <View style={{ paddingHorizontal: theme.spacing.lg, paddingBottom: theme.spacing.sm }}>
              <Button
                label={t('blocked.unblock')}
                variant="secondary"
                size="small"
                accessibilityLabel={`${t('blocked.unblock')} ${item.name}`}
                onPress={() => unblockChat(item.id)}
              />
            </View>
          </View>
        )}
      />
    </ScreenContainer>
  );
}
