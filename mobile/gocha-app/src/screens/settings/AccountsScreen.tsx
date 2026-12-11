import Ionicons from '@expo/vector-icons/Ionicons';
import { useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { SettingsGroup, SettingsPage } from '../../components/app';
import { Button, IconButton, ListRow } from '../../components/ui';
import { useAccounts } from '../../context/AccountsContext';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function AccountsScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { accounts, activeAccountId, switchAccount, unlinkAccount, beginAddAccount } = useAccounts();
  const { refresh } = useAuth();

  return (
    <SettingsPage
      title={t('accounts.title')}
      intro={t('accounts.intro')}
      onBack={() => navigation.navigate('SettingsHome')}>
      <SettingsGroup title={t('accounts.linked')}>
        {accounts.map((account, index) => {
          const active = account.userId === activeAccountId;
          return (
            <ListRow
              key={account.userId}
              title={account.displayName}
              subtitle={account.label}
              divider={index < accounts.length - 1}
              accessibilityHint={active ? t('accounts.active') : t('accounts.switchHint')}
              onPress={async () => {
                if (account.userId === activeAccountId) return;
                const switched = await switchAccount(account.userId, { promptSignIn: true });
                if (switched) {
                  await refresh();
                }
              }}
              right={
                active ? (
                  <Ionicons
                    name="checkmark-circle"
                    size={theme.sizes.iconLg}
                    color={theme.colors.primaryText}
                    accessibilityLabel={t('accounts.active')}
                  />
                ) : (
                  <IconButton
                    icon="close-circle-outline"
                    variant="ghost"
                    accessibilityLabel={t('accounts.unlink')}
                    onPress={() => {
                      void unlinkAccount(account.userId);
                    }}
                  />
                )
              }
            />
          );
        })}
      </SettingsGroup>

      <Button label={t('accounts.linkAnother')} icon="add" fullWidth onPress={beginAddAccount} />
    </SettingsPage>
  );
}
