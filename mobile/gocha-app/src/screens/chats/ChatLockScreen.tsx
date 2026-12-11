import { useState } from 'react';
import { Text, View } from 'react-native';
import { useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import Ionicons from '@expo/vector-icons/Ionicons';

import { SettingsPage } from '../../components/app/SettingsGroup';
import { Button, TextField } from '../../components/ui';
import { useChat } from '../../chat/ChatContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import type { ChatsStackParamList } from '../../navigation/types';

export function ChatLockScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<ChatsStackParamList>>();
  const route = useRoute<RouteProp<ChatsStackParamList, 'ChatLock'>>();
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const { t } = useLanguage();
  const { verifyLockPin, getChat, preferences, setChatLockPin } = useChat();
  const [pin, setPin] = useState('');
  const [confirmPin, setConfirmPin] = useState('');
  const [setupMode, setSetupMode] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const chat = getChat(route.params.chatId);
  const needsSetup = !preferences.chatLockPin;
  const creating = needsSetup || setupMode;

  function unlock() {
    if (verifyLockPin(pin)) {
      navigation.replace('ChatDetail', { chatId: route.params.chatId });
      return;
    }
    setError(t('chatLock.incorrect'));
  }

  function savePin() {
    if (pin.length < 4) {
      setError(t('chatLock.tooShort'));
      return;
    }
    if (pin !== confirmPin) {
      setError(t('chatLock.mismatch'));
      return;
    }
    setChatLockPin(pin);
    setError(null);
    navigation.replace('ChatDetail', { chatId: route.params.chatId });
  }

  const pinProps = {
    keyboardType: 'number-pad' as const,
    secureTextEntry: true,
    maxLength: 6,
    style: { marginBottom: spacing.md },
  };

  return (
    <SettingsPage title={t('chatLock.title')} onBack={() => navigation.goBack()} keyboard>
      <View style={{ alignItems: 'center', marginBottom: spacing.xl, gap: spacing.md }}>
        <Ionicons name="lock-closed-outline" size={sizes.avatarMd} color={colors.textSecondary} />
        <Text
          style={[
            theme.text.body,
            { color: colors.textSecondary, fontFamily: theme.typography.sans, textAlign: 'center' },
          ]}>
          {creating
            ? t('chatLock.createBody')
            : t('chatLock.enterBody').replace('{name}', chat?.name ?? t('chatLock.thisChat'))}
        </Text>
      </View>

      {creating ? (
        <>
          <TextField
            {...pinProps}
            label={t('chatLock.newPin')}
            value={pin}
            onChangeText={setPin}
          />
          <TextField
            {...pinProps}
            label={t('chatLock.confirmPin')}
            value={confirmPin}
            onChangeText={setConfirmPin}
            error={error ?? undefined}
          />
          <Button label={t('chatLock.saveOpen')} fullWidth onPress={savePin} />
        </>
      ) : (
        <>
          <TextField
            {...pinProps}
            label={t('chatLock.pin')}
            value={pin}
            onChangeText={setPin}
            error={error ?? undefined}
          />
          <Button label={t('chatLock.unlock')} fullWidth onPress={unlock} />
          <Button
            label={t('chatLock.reset')}
            variant="ghost"
            fullWidth
            style={{ marginTop: spacing.sm }}
            onPress={() => setSetupMode(true)}
          />
        </>
      )}
    </SettingsPage>
  );
}
