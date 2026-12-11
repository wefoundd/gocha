import { useState } from 'react';
import { useNavigation } from '@react-navigation/native';

import { SettingsGroup, SettingsPage } from '../../components/app';
import { DurationPickerSheet } from '../../components/chat/DurationPickerSheet';
import { ListRow } from '../../components/ui';
import { useChat } from '../../chat/ChatContext';
import {
  disappearingSettingSummary,
  formatDurationLabel,
} from '../../chat/disappearingMessages';
import { useLanguage } from '../../i18n/LanguageContext';

export function DisappearingMessagesSettingsScreen() {
  const navigation = useNavigation();
  const { t } = useLanguage();
  const { preferences, setDefaultDisappearingTimer } = useChat();
  const [pickerOpen, setPickerOpen] = useState(false);

  const defaultSec = preferences.defaultDisappearingTimerSec;
  const summary = defaultSec === null ? t('common.off') : formatDurationLabel(defaultSec, t);

  return (
    <SettingsPage
      title={t('settings.disappearing')}
      intro={t('disappearing.intro')}
      onBack={() => navigation.goBack()}>
      <SettingsGroup
        footer={`${t('disappearing.footer')} ${disappearingSettingSummary(undefined, defaultSec, t)}.`}>
        <ListRow
          icon="timer-outline"
          title={t('disappearing.defaultTimer')}
          value={summary}
          chevron
          divider={false}
          onPress={() => setPickerOpen(true)}
        />
      </SettingsGroup>

      <DurationPickerSheet
        visible={pickerOpen}
        title={t('disappearing.pickerTitle')}
        showOff
        offLabel={t('common.off')}
        onClose={() => setPickerOpen(false)}
        onSelect={(selection) => {
          if (selection === 'inherit') {
            return;
          }
          setDefaultDisappearingTimer(selection);
        }}
      />
    </SettingsPage>
  );
}
