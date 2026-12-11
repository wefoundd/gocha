import { useState } from 'react';
import { ActivityIndicator, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { ApiError } from '../../api/client';
import { SettingsGroup, SettingsPage } from '../../components/app';
import { Banner, ListRow } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { LANGUAGE_OPTIONS, type AppLanguageCode } from '../../i18n/languages';
import { translate } from '../../i18n/strings';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function LanguageSettingsScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const { theme } = useGochaTheme();
  const { user, updateLanguage } = useAuth();
  const { language, t, setLanguage, restartForDirection } = useLanguage();
  const [saving, setSaving] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);

  const selected = user?.language ?? language;

  async function choose(code: AppLanguageCode) {
    if (code === selected || saving) {
      return;
    }
    setSaving(code);
    setError(null);
    setMessage(null);
    try {
      await updateLanguage(code);
      setLanguage(code);
      // In the new language: `t` still belongs to the old one here.
      setMessage(translate(code, 'language.saved'));
    } catch (err) {
      setError(err instanceof ApiError ? err.message : t('language.couldNotSave'));
    } finally {
      setSaving(null);
    }
  }

  return (
    <SettingsPage title={t('language.title')} intro={t('language.subtitle')} onBack={() => navigation.goBack()}>
      {error || message || restartForDirection ? (
        <View style={{ marginBottom: theme.spacing.lg, gap: theme.spacing.sm }}>
          {error ? <Banner tone="error" message={error} /> : null}
          {message ? <Banner tone="success" message={message} /> : null}
          {restartForDirection ? <Banner tone="info" message={t('language.restartForDirection')} /> : null}
        </View>
      ) : null}
      <SettingsGroup>
        {LANGUAGE_OPTIONS.map((option, index) => {
          const isSelected = option.code === selected;
          return (
            <ListRow
              key={option.code}
              title={option.nativeName}
              subtitle={option.name}
              divider={index < LANGUAGE_OPTIONS.length - 1}
              onPress={() => void choose(option.code)}
              right={
                saving === option.code ? (
                  <ActivityIndicator size="small" color={theme.colors.primaryText} />
                ) : isSelected ? (
                  <Ionicons
                    name="checkmark"
                    size={theme.sizes.icon}
                    color={theme.colors.primaryText}
                    accessibilityLabel={t('common.selected')}
                  />
                ) : undefined
              }
            />
          );
        })}
      </SettingsGroup>
    </SettingsPage>
  );
}
