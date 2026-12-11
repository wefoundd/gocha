import { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Switch, Text, View } from 'react-native';

import { fetchAppMeta, type AccountChannel } from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import { normalizeIdentifier } from '../../auth/accountChannel';
import { confirmPhoneSms, sendPhoneSms } from '../../auth/phoneFirebase';
import { PHONE_SIGN_IN_SUPPORTED } from '../../auth/phoneSupport';
import { MEDIA_PICKING_SUPPORTED, pickImage, toUploadFile } from '../../chat/pickMedia';
import { AuthLayout } from '../../components/auth/AuthLayout';
import { RecaptchaLegalNote } from '../../components/auth/RecaptchaLegalNote';
import { RecaptchaSlot } from '../../components/auth/RecaptchaSlot';
import { Avatar, Banner, Button, ListRow, TextField } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

export function OnboardingScreen() {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user, finishOnboarding, uploadProfileAvatar, requestAuthCode, verifyWithOtp } = useAuth();
  const [displayName, setDisplayName] = useState(user?.displayName ?? '');
  const [username, setUsername] = useState(user?.username ?? '');
  const [status, setStatus] = useState(user?.status ?? '');
  const [bio, setBio] = useState(user?.bio ?? '');
  const [optionalContact, setOptionalContact] = useState('');
  const [linkStep, setLinkStep] = useState(false);
  const [linkCode, setLinkCode] = useState('');
  const [discoverable, setDiscoverable] = useState(user?.discoverable ?? false);
  const [avatarPreview, setAvatarPreview] = useState<string | null>(user?.avatarUrl ?? null);
  const [pendingAvatar, setPendingAvatar] = useState<Blob | null>(null);
  const [pendingFilename, setPendingFilename] = useState('avatar.png');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!user) {
      return;
    }

    const fallbackName =
      user.displayName && user.displayName !== 'Gocha user' ? user.displayName : '';
    setDisplayName(fallbackName);
    setUsername(user.username ?? '');
    setStatus(user.status ?? '');
    setBio(user.bio ?? '');
    setDiscoverable(user.discoverable);
    if (!pendingAvatar && user.avatarUrl) {
      setAvatarPreview(user.avatarUrl);
    }
  }, [user, pendingAvatar]);

  async function pickAvatar() {
    const picked = await pickImage();
    if (!picked) {
      return;
    }
    setPendingAvatar(await toUploadFile(picked));
    setPendingFilename(picked.fileName);
    setAvatarPreview(picked.uri);
  }

  const optionalChannel: AccountChannel = user?.primaryLoginChannel === 'phone' ? 'email' : 'phone';
  // Adding a phone needs browser-based verification; native skips it.
  const showOptionalContact = optionalChannel === 'email' || PHONE_SIGN_IN_SUPPORTED;

  async function requestOptionalLink(identifier: string): Promise<void> {
    await requestAuthCode(identifier, 'link', { channel: optionalChannel });
    if (optionalChannel === 'phone') {
      const meta = await fetchAppMeta();
      if (!meta.auth.firebase) {
        throw new Error(t('onboarding.phoneNotConfigured'));
      }
      await sendPhoneSms(meta.auth.firebase, identifier);
    }
  }

  async function saveProfileAndAvatar(): Promise<void> {
    const trimmedName = displayName.trim();
    await finishOnboarding({
      displayName: trimmedName,
      username: username.trim() || undefined,
      status: status.trim() || undefined,
      bio: bio.trim() || undefined,
      discoverable,
    });

    if (pendingAvatar) {
      try {
        await uploadProfileAvatar(pendingAvatar, pendingFilename);
      } catch {
        // Profile is already saved; avatar can be retried later.
      }
    }
  }

  async function handleSubmit() {
    const trimmedName = displayName.trim();
    if (!trimmedName) {
      setError(t('onboarding.nameRequired'));
      return;
    }

    const optional = optionalContact.trim();
    if (optional && !linkStep) {
      const normalized = normalizeIdentifier(optionalChannel, optional);
      if (optionalChannel === 'email' && !normalized.includes('@')) {
        setError(t('auth.invalidEmail'));
        return;
      }
      if (optionalChannel === 'phone' && normalized.length < 9) {
        setError(t('onboarding.invalidPhone'));
        return;
      }

      setLoading(true);
      setError(null);
      try {
        await requestOptionalLink(normalized);
        setOptionalContact(normalized);
        setLinkStep(true);
      } catch (err) {
        setError(formatApiError(err, t('onboarding.sendCodeFailed')));
      } finally {
        setLoading(false);
      }
      return;
    }

    setLoading(true);
    setError(null);
    try {
      if (linkStep) {
        const digits = linkCode.replace(/\D/g, '');
        if (digits.length !== 6) {
          setError(t('auth.enterSixDigitCode'));
          setLoading(false);
          return;
        }
        const identifier = normalizeIdentifier(optionalChannel, optionalContact);
        let firebaseIdToken: string | undefined;
        if (optionalChannel === 'phone') {
          firebaseIdToken = await confirmPhoneSms(digits);
        }
        await verifyWithOtp(identifier, digits, 'link', {
          channel: optionalChannel,
          firebaseIdToken,
        });
      }
      await saveProfileAndAvatar();
    } catch (err) {
      setError(formatApiError(err, t('onboarding.saveFailed')));
    } finally {
      setLoading(false);
    }
  }

  async function handleSkipOptional() {
    const trimmedName = displayName.trim();
    if (!trimmedName) {
      setError(t('onboarding.nameRequired'));
      return;
    }

    setLoading(true);
    setError(null);
    try {
      await saveProfileAndAvatar();
    } catch (err) {
      setError(formatApiError(err, t('onboarding.saveFailed')));
    } finally {
      setLoading(false);
    }
  }

  const { colors, spacing, radii } = theme;
  const font = { fontFamily: theme.typography.sans };
  const caption = [theme.text.caption, font, { color: colors.textSecondary }];
  const optionalLabel =
    optionalChannel === 'email' ? t('onboarding.emailOptional') : t('onboarding.phoneOptional');

  return (
    <AuthLayout
      title={t('onboarding.title')}
      subtitle={user?.needsOnboarding ? t('onboarding.subtitleRequired') : t('onboarding.subtitle')}>
      <Pressable
        onPress={pickAvatar}
        disabled={!MEDIA_PICKING_SUPPORTED}
        accessibilityRole={MEDIA_PICKING_SUPPORTED ? 'button' : undefined}
        style={[styles.avatarRow, { gap: spacing.md }]}>
        <Avatar
          name={displayName || user?.displayName || ''}
          uri={avatarPreview}
          size="large"
          decorative
        />
        <View style={styles.flex}>
          {MEDIA_PICKING_SUPPORTED ? (
            <Text style={[theme.text.label, font, { color: colors.primaryText }]}>
              {t('onboarding.addAvatar')}
            </Text>
          ) : null}
          <Text style={caption}>
            {MEDIA_PICKING_SUPPORTED ? t('onboarding.avatarHint') : t('onboarding.avatarHintWeb')}
          </Text>
        </View>
      </Pressable>

      <TextField
        label={t('onboarding.name')}
        value={displayName}
        onChangeText={setDisplayName}
        autoComplete="name"
      />
      <TextField
        label={t('onboarding.username')}
        helperText={t('onboarding.usernameHint')}
        value={username}
        onChangeText={(text) => setUsername(text.toLowerCase())}
        autoCapitalize="none"
        autoCorrect={false}
      />
      <TextField label={t('onboarding.status')} value={status} onChangeText={setStatus} />
      <TextField label={t('onboarding.bio')} value={bio} onChangeText={setBio} multiline />
      {linkStep ? (
        <TextField
          label={t('auth.codeLabel')}
          value={linkCode}
          onChangeText={(text) => setLinkCode(text.replace(/\D/g, '').slice(0, 6))}
          keyboardType="number-pad"
          autoComplete="one-time-code"
        />
      ) : showOptionalContact ? (
        <TextField
          label={optionalLabel}
          value={optionalContact}
          onChangeText={setOptionalContact}
          autoCapitalize="none"
          keyboardType={optionalChannel === 'email' ? 'email-address' : 'phone-pad'}
          autoComplete={optionalChannel === 'email' ? 'email' : 'tel'}
        />
      ) : null}

      <View
        style={[
          styles.card,
          { backgroundColor: colors.surface, borderColor: colors.border, borderRadius: radii.card },
        ]}>
        <ListRow
          icon="search-outline"
          title={t('onboarding.discoverable')}
          subtitle={t('onboarding.discoverableHint')}
          divider={false}
          right={
            <Switch
              value={discoverable}
              onValueChange={setDiscoverable}
              trackColor={{ false: colors.border, true: colors.primary }}
              accessibilityLabel={t('onboarding.discoverable')}
            />
          }
        />
      </View>

      {optionalChannel === 'phone' && showOptionalContact ? <RecaptchaSlot /> : null}

      {error ? <Banner tone="error" message={error} /> : null}

      <Button
        fullWidth
        label={linkStep ? t('onboarding.verifyAndContinue') : t('consent.continue')}
        loading={loading}
        onPress={() => {
          void handleSubmit();
        }}
      />
      {optionalChannel === 'phone' && showOptionalContact ? <RecaptchaLegalNote /> : null}
      {optionalContact.trim() || linkStep ? (
        <Button
          fullWidth
          variant="ghost"
          label={optionalChannel === 'email' ? t('onboarding.skipEmail') : t('onboarding.skipPhone')}
          onPress={() => {
            void handleSkipOptional();
          }}
        />
      ) : null}
    </AuthLayout>
  );
}

const styles = StyleSheet.create({
  avatarRow: { flexDirection: 'row', alignItems: 'center' },
  flex: { flex: 1 },
  card: { borderWidth: StyleSheet.hairlineWidth, overflow: 'hidden' },
});
