import { Image, Pressable, Text, View, StyleSheet, Platform } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import type { ProfileCardBody, ProfileCardType } from '../../api/client';
import { BrandLogo } from '../brand/BrandLogo';
import { Button } from '../ui/Button';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { profileCardIcon } from '../../profileCards/profileCardMeta';
import { useGochaTheme } from '../../theme';

type Props = {
  displayName: string;
  title: string;
  type: ProfileCardType;
  headline?: string | null;
  photoUrl?: string | null;
  body: ProfileCardBody;
  primaryLabel: string;
  primaryLoading?: boolean;
  onPrimary: () => void;
  secondaryLabel?: string;
  onSecondary?: () => void;
  onLogoPress?: () => void;
};

const DETAIL_FIELDS: { key: keyof ProfileCardBody; label: StringKey }[] = [
  { key: 'company', label: 'editCard.company' },
  { key: 'role', label: 'editCard.role' },
  { key: 'location', label: 'editCard.location' },
  { key: 'lookingFor', label: 'editCard.lookingFor' },
  { key: 'skills', label: 'editCard.skills' },
  { key: 'interests', label: 'editCard.interests' },
  { key: 'website', label: 'editCard.website' },
  { key: 'about', label: 'editCard.about' },
  { key: 'details', label: 'editCard.details' },
];

/** Labelled values of a profile card on one surface; empty fields are skipped. */
export function ProfileCardDetails({ body }: { body: ProfileCardBody }) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, radii } = theme;
  const rows = DETAIL_FIELDS.filter((field) => Boolean(body[field.key]));
  if (rows.length === 0) {
    return null;
  }
  const font = { fontFamily: theme.typography.sans };

  return (
    <View
      style={[
        styles.sheet,
        { backgroundColor: colors.surface, borderColor: colors.border, borderRadius: radii.card },
      ]}>
      {rows.map((field, index) => (
        <View
          key={field.key}
          style={{
            paddingHorizontal: spacing.lg,
            paddingVertical: spacing.md,
            gap: spacing.xs,
            borderBottomColor: colors.border,
            borderBottomWidth: index < rows.length - 1 ? StyleSheet.hairlineWidth : 0,
          }}>
          <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>{t(field.label)}</Text>
          <Text style={[theme.text.body, font, { color: colors.text }]}>{body[field.key]}</Text>
        </View>
      ))}
    </View>
  );
}

/** Profile photo, or the card type's icon on a tinted circle. */
export function ProfileCardPhoto({ photoUrl, type }: { photoUrl?: string | null; type: ProfileCardType }) {
  const { theme } = useGochaTheme();
  const size = theme.sizes.avatarLg * 2;
  const box = { width: size, height: size, borderRadius: size / 2 };
  if (photoUrl) {
    return <Image source={{ uri: photoUrl }} style={[box, styles.center]} />;
  }
  return (
    <View style={[box, styles.center, { backgroundColor: theme.colors.primarySoft }]}>
      <Ionicons name={profileCardIcon(type)} size={theme.sizes.avatarMd} color={theme.colors.primaryText} />
    </View>
  );
}

export function ProfileCardPage({
  displayName,
  title,
  type,
  headline,
  photoUrl,
  body,
  primaryLabel,
  primaryLoading,
  onPrimary,
  secondaryLabel,
  onSecondary,
  onLogoPress,
}: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing } = theme;
  const font = { fontFamily: theme.typography.sans };
  const logo = <BrandLogo size={theme.sizes.avatarLg} />;

  return (
    <View style={[styles.page, { gap: spacing.sm, paddingBottom: spacing.xl }]}>
      <View style={[styles.center, { marginBottom: spacing.lg }]}>
        {onLogoPress ? (
          Platform.OS === 'web' ? (
            <button
              type="button"
              onClick={onLogoPress}
              aria-label="Gocha"
              style={{ background: 'transparent', border: 0, padding: 0, cursor: 'pointer' }}>
              {logo}
            </button>
          ) : (
            <Pressable onPress={onLogoPress} accessibilityRole="button" accessibilityLabel="Gocha">
              {logo}
            </Pressable>
          )
        ) : (
          logo
        )}
      </View>

      <View style={styles.center}>
        <ProfileCardPhoto photoUrl={photoUrl} type={type} />
      </View>

      <Text
        accessibilityRole="header"
        style={[theme.text.largeTitle, font, styles.centerText, { color: colors.text, marginTop: spacing.sm }]}>
        {displayName}
      </Text>
      <Text style={[theme.text.label, font, styles.centerText, { color: colors.primaryText }]}>{title}</Text>
      {headline ? (
        <Text style={[theme.text.body, font, styles.centerText, { color: colors.textSecondary }]}>
          {headline}
        </Text>
      ) : null}

      <View style={{ marginTop: spacing.lg }}>
        <ProfileCardDetails body={body} />
      </View>

      <View style={{ marginTop: spacing.xl, gap: spacing.md }}>
        <Button label={primaryLabel} loading={primaryLoading} fullWidth onPress={onPrimary} />
        {secondaryLabel && onSecondary ? (
          <Button label={secondaryLabel} variant="secondary" fullWidth onPress={onSecondary} />
        ) : null}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  page: {
    width: '100%',
    maxWidth: 440,
    alignSelf: 'center',
  },
  center: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  centerText: {
    textAlign: 'center',
  },
  sheet: {
    borderWidth: StyleSheet.hairlineWidth,
    overflow: 'hidden',
  },
});
