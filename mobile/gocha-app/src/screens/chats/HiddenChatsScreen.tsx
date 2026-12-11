import { useState } from 'react';
import { FlatList, ScrollView, StyleSheet, Text } from 'react-native';
import { useNavigation, type NavigationProp } from '@react-navigation/native';

import { ScreenContainer } from '../../components/app';
import { ChatListItem } from '../../components/chat';
import { Banner, Button, EmptyState, ScreenHeader, TextField } from '../../components/ui';
import { useChat } from '../../chat/ChatContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { ChatsStackParamList, RootTabParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function HiddenChatsScreen() {
  const navigation = useNavigation<NavigationProp<ChatsStackParamList & RootTabParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { hiddenChats, verifyHiddenPin, preferences, setHiddenChatsPin } = useChat();
  const [unlocked, setUnlocked] = useState(false);
  const [pin, setPin] = useState('');
  const [confirmPin, setConfirmPin] = useState('');
  const [setupMode, setSetupMode] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const needsSetup = !preferences.hiddenChatsPin;
  const { colors, spacing } = theme;
  const header = (
    <ScreenHeader title={t('settings.hiddenChats')} onBack={() => navigation.goBack()} backLabel={t('common.back')} />
  );
  const pinProps = {
    secureTextEntry: true,
    keyboardType: 'number-pad' as const,
    maxLength: 6,
  };

  if (!unlocked) {
    const creating = needsSetup || setupMode;
    return (
      <ScreenContainer>
        {header}
        <ScrollView
          keyboardShouldPersistTaps="handled"
          contentContainerStyle={[styles.gate, { padding: spacing.lg, gap: spacing.lg }]}>
          <Text style={[theme.text.body, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
            {creating ? t('hidden.createHint') : t('hidden.enterHint')}
          </Text>
          {creating ? (
            <>
              <TextField label={t('hidden.newPin')} value={pin} onChangeText={setPin} {...pinProps} />
              <TextField
                label={t('hidden.confirmPin')}
                value={confirmPin}
                onChangeText={setConfirmPin}
                {...pinProps}
              />
              {error ? <Banner tone="error" message={error} /> : null}
              <Button
                label={t('hidden.savePin')}
                fullWidth
                onPress={() => {
                  if (pin.length < 4) {
                    setError(t('hidden.pinTooShort'));
                    return;
                  }
                  if (pin !== confirmPin) {
                    setError(t('hidden.pinMismatch'));
                    return;
                  }
                  setHiddenChatsPin(pin);
                  setError(null);
                  setUnlocked(true);
                }}
              />
            </>
          ) : (
            <>
              <TextField label={t('hidden.pin')} value={pin} onChangeText={setPin} {...pinProps} />
              {error ? <Banner tone="error" message={error} /> : null}
              <Button
                label={t('hidden.unlock')}
                fullWidth
                onPress={() => {
                  if (verifyHiddenPin(pin)) {
                    setError(null);
                    setUnlocked(true);
                    return;
                  }
                  setError(t('hidden.pinWrong'));
                }}
              />
              <Button
                label={t('hidden.resetPin')}
                variant="ghost"
                fullWidth
                onPress={() => setSetupMode(true)}
              />
            </>
          )}
        </ScrollView>
      </ScreenContainer>
    );
  }

  return (
    <ScreenContainer>
      {header}
      <FlatList
        data={hiddenChats}
        keyExtractor={(item) => item.id}
        contentContainerStyle={hiddenChats.length === 0 ? styles.grow : undefined}
        ListEmptyComponent={<EmptyState icon="eye-off-outline" title={t('hidden.empty')} />}
        renderItem={({ item }) => (
          <ChatListItem
            chat={item}
            onPress={() => {
              // This screen is in both the Chats and the Settings stacks; only
              // the Chats stack has ChatDetail, so from Settings go through the tab.
              const routeNames = navigation.getState()?.routeNames ?? [];
              if (routeNames.includes('ChatDetail')) {
                navigation.navigate('ChatDetail', { chatId: item.id });
              } else {
                navigation.navigate('ChatsTab', {
                  screen: 'ChatDetail',
                  params: { chatId: item.id },
                });
              }
            }}
          />
        )}
      />
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  gate: { width: '100%', maxWidth: 480, alignSelf: 'center' },
  grow: { flexGrow: 1 },
});
