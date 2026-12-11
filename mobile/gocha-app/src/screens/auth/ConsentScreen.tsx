import { useState, type ReactNode } from 'react';
import { Linking, Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { formatApiError } from '../../api/formatApiError';
import { AuthLayout } from '../../components/auth/AuthLayout';
import { Banner, Button, ListRow, Switch } from '../../components/ui';
import { LEGAL_URLS } from '../../config/api';
import { AI_CONSENT_ALWAYS_ON_VERSION, aiConsentWordingVersion } from '../../auth/aiConsent';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

/**
 * Shown once after sign-in, before the main app:
 * - Terms of Use agreement with zero tolerance for objectionable content
 *   (App Store guideline 1.2 for apps with user-generated content).
 * - The choice to send message text to OpenAI for AI features
 *   (App Store guideline 5.1.2). Off unless the user turns it on.
 *
 * The legal wording lives in `consent.*` keys and stays English in every
 * language until the owner approves translations.
 *
 * When the server asks for consent version 2 (4-02) the AI card shows the
 * always-on wording, `aiConsent.bodyV2`: a draft that needs lawyer review and
 * is not shown while the server asks for version 1 (the default).
 */
export function ConsentScreen() {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, radii, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };
  const { user, completeConsent, signOut } = useAuth();
  const needsTerms = user?.termsAccepted === false;
  const needsAiChoice = user?.aiConsentDecided === false;
  const alwaysOnWording = aiConsentWordingVersion(user) >= AI_CONSENT_ALWAYS_ON_VERSION;
  const [agreed, setAgreed] = useState(!needsTerms);
  const [aiEnabled, setAiEnabled] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function handleContinue() {
    setSaving(true);
    setError(null);
    try {
      await completeConsent({
        acceptTerms: needsTerms,
        aiEnabled: needsAiChoice ? aiEnabled : null,
      });
    } catch (err) {
      setError(formatApiError(err, t('consent.saveFailed')));
    } finally {
      setSaving(false);
    }
  }

  const card = [
    styles.card,
    {
      backgroundColor: colors.surface,
      borderColor: colors.border,
      borderRadius: radii.card,
      padding: spacing.lg,
      gap: spacing.sm,
    },
  ];
  const heading = [theme.text.title, font, { color: colors.text }];
  const body = [theme.text.body, font, { color: colors.textSecondary }];
  const link = { color: colors.primaryText, textDecorationLine: 'underline' as const };

  // "I agree to the {terms} and the {privacy}." with the two names as links.
  const agreeParts: ReactNode[] = t('consent.agree')
    .split(/(\{terms\}|\{privacy\})/)
    .map((part, index) => {
      if (part === '{terms}' || part === '{privacy}') {
        const terms = part === '{terms}';
        return (
          <Text
            key={index}
            accessibilityRole="link"
            style={link}
            onPress={() => void Linking.openURL(terms ? LEGAL_URLS.terms : LEGAL_URLS.privacy)}>
            {terms ? t('consent.termsOfUse') : t('consent.privacyPolicy')}
          </Text>
        );
      }
      return part;
    });

  return (
    <AuthLayout title={t('consent.title')} centered>
      {needsTerms ? (
        <View style={card}>
          <Text accessibilityRole="header" style={heading}>
            {t('consent.rulesTitle')}
          </Text>
          <Text style={body}>{t('consent.rulesBody')}</Text>
          <Pressable
            style={[styles.checkRow, { gap: spacing.md, minHeight: sizes.touch }]}
            accessibilityRole="checkbox"
            accessibilityState={{ checked: agreed }}
            onPress={() => setAgreed((value) => !value)}>
            <Ionicons
              name={agreed ? 'checkbox' : 'square-outline'}
              size={sizes.iconLg}
              color={colors.primaryText}
            />
            <Text style={[theme.text.body, font, styles.flex, { color: colors.text }]}>
              {agreeParts}
            </Text>
          </Pressable>
        </View>
      ) : null}

      {needsAiChoice ? (
        <View style={card}>
          <Text accessibilityRole="header" style={heading}>
            {t('consent.aiTitle')}
          </Text>
          <Text style={body}>{t(alwaysOnWording ? 'aiConsent.bodyV2' : 'consent.aiBody')}</Text>
          <View style={{ marginHorizontal: -spacing.lg }}>
            <ListRow
              title={t('consent.allowAi')}
              divider={false}
              right={
                <Switch
                  value={aiEnabled}
                  onValueChange={setAiEnabled}
                  accessibilityLabel={t('consent.allowAi')}
                />
              }
            />
          </View>
        </View>
      ) : null}

      {error ? <Banner tone="error" message={error} /> : null}

      <Button
        fullWidth
        label={t('consent.continue')}
        loading={saving}
        disabled={!agreed || saving}
        onPress={() => void handleContinue()}
      />
      <Button fullWidth variant="ghost" label={t('settings.signOut')} onPress={() => void signOut()} />
    </AuthLayout>
  );
}

const styles = StyleSheet.create({
  card: { borderWidth: StyleSheet.hairlineWidth },
  checkRow: { flexDirection: 'row', alignItems: 'center' },
  flex: { flex: 1 },
});
