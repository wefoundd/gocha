import { useState } from 'react';
import { View } from 'react-native';
import { useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { SettingsPage } from '../../components/app';
import { Banner, Button, TextField } from '../../components/ui';
import { ApiError, updateUsername } from '../../api/client';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function UsernameSettingsScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user, refresh } = useAuth();
  const [username, setUsername] = useState(user?.username ?? '');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);

  async function save() {
    const value = username.trim().toLowerCase();
    if (value.length < 3) {
      setError(t('username.tooShort'));
      return;
    }
    if (!/^[a-z0-9_]+$/.test(value)) {
      setError(t('username.invalid'));
      return;
    }
    setLoading(true);
    setError(null);
    setMessage(null);
    try {
      await updateUsername(value);
      await refresh();
      setMessage(t('username.saved').replace('{username}', value));
    } catch (err) {
      setError(err instanceof ApiError ? err.message : t('username.saveFailed'));
    } finally {
      setLoading(false);
    }
  }

  return (
    <SettingsPage
      title={t('settings.username')}
      intro={t('username.intro')}
      onBack={() => navigation.goBack()}
      keyboard>
      <View style={{ gap: theme.spacing.lg }}>
        <TextField
          label={t('settings.username')}
          value={username}
          onChangeText={(text) => setUsername(text.toLowerCase())}
          autoCapitalize="none"
          autoCorrect={false}
          placeholder={t('username.placeholder')}
          // "@" before the handle, as in a mention.
          icon="at"
          error={error ?? undefined}
        />
        {message ? <Banner tone="success" message={message} /> : null}
        <Button label={t('username.save')} loading={loading} fullWidth onPress={() => void save()} />
      </View>
    </SettingsPage>
  );
}
