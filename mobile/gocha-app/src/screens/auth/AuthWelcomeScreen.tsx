import { StyleSheet, Text, View } from 'react-native';

import { AuthLayout } from '../../components/auth/AuthLayout';
import { BrandLogo } from '../../components/brand/BrandLogo';
import { Button } from '../../components/ui';
import { useLanguage } from '../../i18n/LanguageContext';
import { PHONE_SIGN_IN_SUPPORTED } from '../../auth/phoneSupport';
import { useGochaTheme } from '../../theme';

type Props = {
  onSignIn: () => void;
  onSignUp: () => void;
};

export function AuthWelcomeScreen({ onSignIn, onSignUp }: Props) {
  const { t } = useLanguage();
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };

  return (
    <AuthLayout centered>
      <View style={[styles.hero, { gap: spacing.sm, marginBottom: spacing.xl }]}>
        <BrandLogo size={sizes.avatarLg * 1.5} accessibilityLabel={t('auth.logo')} />
        <Text
          accessibilityRole="header"
          style={[theme.text.largeTitle, font, { color: colors.text, marginTop: spacing.sm }]}>
          Gocha
        </Text>
        <Text style={[theme.text.body, font, styles.center, { color: colors.textSecondary }]}>
          {t('auth.tagline')}
        </Text>
        {PHONE_SIGN_IN_SUPPORTED ? (
          <Text style={[theme.text.caption, font, styles.center, { color: colors.textSecondary }]}>
            {t('auth.signInNote')}
          </Text>
        ) : null}
      </View>
      <Button label={t('auth.signUp')} onPress={onSignUp} fullWidth />
      <Button label={t('auth.signIn')} variant="secondary" onPress={onSignIn} fullWidth />
    </AuthLayout>
  );
}

const styles = StyleSheet.create({
  hero: { alignItems: 'center' },
  center: { textAlign: 'center' },
});
