import { useState } from 'react';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { SettingsGroup, SettingsPage } from '../../components/app';
import { Button, ListRow } from '../../components/ui';
import { useLanguage } from '../../i18n/LanguageContext';
import { PROFILE_CARD_TYPES, profileCardTypeKeys } from '../../profileCards/profileCardMeta';
import type { ProfileCardType } from '../../api/client';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function AddProfileCardScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const [selected, setSelected] = useState<ProfileCardType>('professional');

  return (
    <SettingsPage
      title={t('profileCards.add')}
      intro={t('profileCards.addIntro')}
      onBack={() => navigation.goBack()}>
      <SettingsGroup title={t('profileCards.type')}>
        {PROFILE_CARD_TYPES.map((item, index) => {
          const keys = profileCardTypeKeys(item.type);
          return (
            <ListRow
              key={item.type}
              title={t(keys.label)}
              subtitle={t(keys.description)}
              left={
                <Ionicons
                  name={item.icon}
                  size={theme.sizes.iconLg}
                  color={selected === item.type ? theme.colors.primaryText : theme.colors.textSecondary}
                />
              }
              chevron
              divider={index < PROFILE_CARD_TYPES.length - 1}
              onPress={() => {
                setSelected(item.type);
                navigation.navigate('EditProfileCard', { type: item.type });
              }}
            />
          );
        })}
      </SettingsGroup>

      <Button
        label={t('common.continue')}
        fullWidth
        onPress={() => navigation.navigate('EditProfileCard', { type: selected })}
      />
    </SettingsPage>
  );
}
