import { useEffect, useState } from 'react';
import { Linking, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { formatApiError } from '../../api/formatApiError';
import { shouldAskAiConsentAgain } from '../../auth/aiConsent';
import { LEGAL_URLS } from '../../config/api';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import { Banner, Button, Sheet } from '../ui';

type IconName = keyof typeof Ionicons.glyphMap;

const SECTIONS: { icon: IconName; title: StringKey; body: StringKey[]; privacyLink?: boolean }[] = [
  {
    icon: 'sparkles-outline',
    title: 'aiConsent.reask.newTitle',
    body: ['aiConsent.reask.newBackground', 'aiConsent.reask.newFeatures'],
  },
  {
    icon: 'cloud-upload-outline',
    title: 'aiConsent.reask.dataTitle',
    body: ['aiConsent.reask.data'],
    privacyLink: true,
  },
  { icon: 'toggle-outline', title: 'aiConsent.reask.controlTitle', body: ['aiConsent.reask.control'] },
];

/**
 * Asks a user who already has AI on to agree to the newer, always-on wording
 * (4-02, docs/design/ai-consent.md). Agree records the new version. Not now
 * (also the close button and the backdrop) keeps everything they had and
 * tells the server not to show the sheet again for this version.
 *
 * The wording is a draft that needs lawyer review (`aiConsentStrings.ts`);
 * the server only asks for it once the owner raised the required version.
 */
export function AiConsentUpdateSheet({ visible, onClose }: { visible: boolean; onClose: () => void }) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const { t } = useLanguage();
  const { agreeToAiConsentUpdate, deferAiConsentUpdate } = useAuth();
  const [busy, setBusy] = useState<'agree' | 'later' | null>(null);
  const [error, setError] = useState<string | null>(null);
  const font = { fontFamily: theme.typography.sans };

  useEffect(() => {
    if (!visible) {
      setBusy(null);
      setError(null);
    }
  }, [visible]);

  async function agree() {
    if (busy) {
      return;
    }
    setBusy('agree');
    setError(null);
    try {
      await agreeToAiConsentUpdate();
      onClose();
    } catch (err) {
      setError(formatApiError(err, t('aiConsent.reask.failed')));
    } finally {
      setBusy(null);
    }
  }

  async function notNow() {
    if (busy) {
      return;
    }
    setBusy('later');
    try {
      await deferAiConsentUpdate();
    } catch {
      // Saying no must never get in the way: close anyway. The server has not
      // recorded it, so the sheet comes back once on a later start.
    } finally {
      setBusy(null);
      onClose();
    }
  }

  return (
    <Sheet
      visible={visible}
      onClose={() => void notNow()}
      closeLabel={t('aiConsent.reask.close')}
      title={t('aiConsent.reask.title')}
      testID="ai-consent-update-sheet"
      footer={
        <>
          {error ? <Banner tone="error" message={error} /> : null}
          <Text style={[theme.text.caption, font, styles.note, { color: colors.textSecondary }]}>
            {t('aiConsent.reask.laterNote')}
          </Text>
          <Button
            fullWidth
            label={t('aiConsent.reask.agree')}
            loading={busy === 'agree'}
            disabled={busy !== null}
            onPress={() => void agree()}
          />
          <Button
            fullWidth
            variant="ghost"
            label={t('aiConsent.reask.notNow')}
            loading={busy === 'later'}
            disabled={busy !== null}
            onPress={() => void notNow()}
          />
        </>
      }>
      <View style={{ gap: spacing.md }}>
        <Text style={[theme.text.body, font, { color: colors.textSecondary }]}>
          {t('aiConsent.reask.intro')}
        </Text>
        {SECTIONS.map((section) => (
          <View key={section.title} style={[styles.section, { gap: spacing.md }]}>
            <Ionicons name={section.icon} size={sizes.iconLg} color={colors.primaryText} />
            <View style={[styles.flex, { gap: spacing.xs }]}>
              <Text accessibilityRole="header" style={[theme.text.label, font, { color: colors.text }]}>
                {t(section.title)}
              </Text>
              {section.body.map((key) => (
                <Text key={key} style={[theme.text.body, font, { color: colors.textSecondary }]}>
                  {t(key)}
                </Text>
              ))}
              {section.privacyLink ? (
                <Text
                  accessibilityRole="link"
                  style={[theme.text.body, font, styles.link, { color: colors.primaryText }]}
                  onPress={() => void Linking.openURL(LEGAL_URLS.privacy)}>
                  {t('consent.privacyPolicy')}
                </Text>
              ) : null}
            </View>
          </View>
        ))}
      </View>
    </Sheet>
  );
}

/**
 * Mounted once in the main app: shows the sheet one time to a user whose AI
 * consent is on an older wording. After Agree or Not now the server stops
 * asking; closing also hides it for this session whatever the network did.
 */
export function AiConsentReask() {
  const { user } = useAuth();
  const [closedForUserId, setClosedForUserId] = useState<number | null>(null);
  const userId = user?.id ?? null;
  const visible = shouldAskAiConsentAgain(user) && closedForUserId !== userId;

  return <AiConsentUpdateSheet visible={visible} onClose={() => setClosedForUserId(userId)} />;
}

const styles = StyleSheet.create({
  section: { flexDirection: 'row', alignItems: 'flex-start' },
  flex: { flex: 1 },
  link: { textDecorationLine: 'underline', alignSelf: 'flex-start' },
  note: { textAlign: 'center' },
});
