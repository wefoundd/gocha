import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';

import { SettingsGroup, SettingsPage } from '../../components/app';
import { Button, ListRow, Switch, TextField } from '../../components/ui';
import { useChat } from '../../chat/ChatContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

export function ChatListsSettingsScreen() {
  const navigation = useNavigation();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { lists, preferences, setListsEnabled, createList, deleteList, muteList, unmuteList } =
    useChat();
  const [newName, setNewName] = useState('');
  const { spacing } = theme;

  return (
    <SettingsPage title={t('lists.title')} onBack={() => navigation.goBack()} keyboard>
      <SettingsGroup>
        <ListRow
          icon="list-outline"
          title={t('lists.showFilters')}
          divider={false}
          right={
            <Switch
              value={preferences.listsEnabled}
              onValueChange={setListsEnabled}
              accessibilityLabel={t('lists.showFilters')}
            />
          }
        />
      </SettingsGroup>

      {lists.length > 0 ? (
        <SettingsGroup title={t('lists.section')}>
          {lists.map((list, index) => (
            <ListRow
              key={list.id}
              title={list.name}
              subtitle={t('lists.chatCount').replace('{count}', String(list.chatIds.length))}
              divider={index < lists.length - 1}
              right={
                <View style={[styles.actions, { gap: spacing.xs }]}>
                  <Button
                    label={list.muted ? t('lists.unmute') : t('lists.mute')}
                    variant="ghost"
                    size="small"
                    onPress={() => (list.muted ? unmuteList(list.id) : muteList(list.id))}
                  />
                  <Button
                    label={t('common.delete')}
                    variant="ghost"
                    size="small"
                    accessibilityLabel={`${t('common.delete')} ${list.name}`}
                    onPress={() => deleteList(list.id)}
                  />
                </View>
              }
            />
          ))}
        </SettingsGroup>
      ) : null}

      <View style={{ gap: spacing.md }}>
        <TextField
          label={t('lists.new')}
          value={newName}
          onChangeText={setNewName}
          placeholder={t('lists.namePlaceholder')}
        />
        <Button
          label={t('lists.create')}
          icon="add"
          fullWidth
          onPress={() => {
            if (newName.trim()) {
              createList(newName.trim());
              setNewName('');
            }
          }}
        />
      </View>
    </SettingsPage>
  );
}

const styles = StyleSheet.create({
  actions: { flexDirection: 'row', alignItems: 'center' },
});
