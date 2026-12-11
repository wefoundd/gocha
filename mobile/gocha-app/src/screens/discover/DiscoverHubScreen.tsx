import { useState } from 'react';
import { View } from 'react-native';

import { AroundMeScreen } from './AroundMeScreen';
import { BusinessesScreen } from '../businesses/BusinessesScreen';
import { ScreenContainer } from '../../components/app/ScreenContainer';
import { ScreenHeader, SegmentedControl } from '../../components/ui';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

type DiscoverSection = 'around' | 'businesses';

export function DiscoverHubScreen() {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const [section, setSection] = useState<DiscoverSection>('around');

  return (
    <ScreenContainer>
      <ScreenHeader title={t('tabs.discover')} border={false} />
      <View style={{ paddingHorizontal: theme.spacing.lg, paddingBottom: theme.spacing.sm }}>
        <SegmentedControl
          accessibilityLabel={t('tabs.discover')}
          value={section}
          onChange={setSection}
          options={[
            { value: 'around', label: t('discover.aroundMe') },
            { value: 'businesses', label: t('discover.businesses') },
          ]}
        />
      </View>
      {section === 'around' ? <AroundMeScreen /> : <BusinessesScreen embedded />}
    </ScreenContainer>
  );
}
