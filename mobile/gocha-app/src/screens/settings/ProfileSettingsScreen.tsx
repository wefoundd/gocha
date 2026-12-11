import { useEffect, useState } from 'react';
import { Image, Pressable, StyleSheet, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { fetchAppMeta, type AccountChannel } from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import { normalizeIdentifier } from '../../auth/accountChannel';
import { confirmPhoneSms, sendPhoneSms } from '../../auth/phoneFirebase';
import { PHONE_SIGN_IN_SUPPORTED } from '../../auth/phoneSupport';
import { MEDIA_PICKING_SUPPORTED, pickImage, toUploadFile } from '../../chat/pickMedia';
import { ProfileAvatar, SettingsGroup, SettingsPage } from '../../components/app';
import { RecaptchaLegalNote } from '../../components/auth/RecaptchaLegalNote';
import { RecaptchaSlot } from '../../components/auth/RecaptchaSlot';
import { Banner, Button, ListRow, Switch, TextField } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function ProfileSettingsScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user, updateProfile, uploadProfileAvatar, requestAuthCode, verifyWithOtp } = useAuth();
  const [displayName, setDisplayName] = useState(user?.displayName ?? '');
  const [status, setStatus] = useState(user?.status ?? '');
  const [bio, setBio] = useState(user?.bio ?? '');
  const [optionalContact, setOptionalContact] = useState('');
  const [linkCode, setLinkCode] = useState('');
  const [linkSent, setLinkSent] = useState(false);
  const [linkLoading, setLinkLoading] = useState(false);
  const [discoverable, setDiscoverable] = useState(user?.discoverable ?? false);
  const [pendingAvatar, setPendingAvatar] = useState<Blob | null>(null);
  const [avatarPreview, setAvatarPreview] = useState<string | null>(null);
  const [pendingFilename, setPendingFilename] = useState('avatar.png');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);

  useEffect(() => {
    if (!user) return;
    setDisplayName(user.displayName ?? '');
    setStatus(user.status ?? '');
    setBio(user.bio ?? '');
    setDiscoverable(user.discoverable);
    if (!user.emailVerified && user.email) {
      setOptionalContact(user.email);
    } else if (!user.phoneVerified && user.phone) {
      setOptionalContact(user.phone);
    }
  }, [user]);

  async function pickAvatar() {
    const picked = await pickImage();
    if (!picked) {
      return;
    }
    setPendingAvatar(await toUploadFile(picked));
    setPendingFilename(picked.fileName);
    setAvatarPreview(picked.uri);
  }

  async function handleLinkContact() {
    const channel: AccountChannel = !user?.emailVerified ? 'email' : 'phone';
    const normalized = normalizeIdentifier(channel, optionalContact);
    if (!normalized) {
      setError(channel === 'email' ? t('profile.enterEmail') : t('profile.enterPhone'));
      return;
    }
    if (channel === 'email' && !normalized.includes('@')) {
      setError(t('profile.invalidEmail'));
      return;
    }

    setLinkLoading(true);
    setError(null);
    setMessage(null);
    try {
      if (!linkSent) {
        await requestAuthCode(normalized, 'link', { channel });
        if (channel === 'phone') {
          const meta = await fetchAppMeta();
          if (!meta.auth.firebase) {
            throw new Error(t('profile.phoneNotConfigured'));
          }
          await sendPhoneSms(meta.auth.firebase, normalized);
        }
        setOptionalContact(normalized);
        setLinkSent(true);
        setMessage(t('profile.codeSent'));
        return;
      }

      const digits = linkCode.replace(/\D/g, '');
      if (digits.length !== 6) {
        setError(t('profile.enterCode'));
        return;
      }
      let firebaseIdToken: string | undefined;
      if (channel === 'phone') {
        firebaseIdToken = await confirmPhoneSms(digits);
      }
      await verifyWithOtp(normalized, digits, 'link', { channel, firebaseIdToken });
      setOptionalContact('');
      setLinkCode('');
      setLinkSent(false);
      setMessage(channel === 'email' ? t('profile.emailAdded') : t('profile.phoneAdded'));
    } catch (err) {
      setError(formatApiError(err, t('profile.verifyFailed')));
    } finally {
      setLinkLoading(false);
    }
  }

  async function handleSave() {
    const trimmedName = displayName.trim();
    if (!trimmedName) {
      setError(t('profile.nameRequired'));
      return;
    }

    setLoading(true);
    setError(null);
    setMessage(null);
    try {
      await updateProfile({
        displayName: trimmedName,
        status: status.trim() || undefined,
        bio: bio.trim() || undefined,
        discoverable,
      });

      if (pendingAvatar) {
        try {
          await uploadProfileAvatar(pendingAvatar, pendingFilename);
        } catch {
          setMessage(t('profile.avatarFailed'));
          return;
        }
      }

      setMessage(t('profile.saved'));
      setPendingAvatar(null);
      setAvatarPreview(null);
    } catch (err) {
      setError(formatApiError(err, t('profile.saveFailed')));
    } finally {
      setLoading(false);
    }
  }

  const { spacing, sizes } = theme;
  const avatarSize = sizes.avatarLg + sizes.avatarMd;
  const contactState = (verified: boolean | undefined, value: string | null | undefined) =>
    t(verified ? 'profile.verified' : value ? 'profile.unverified' : 'profile.optional');
  const addingEmail = !user?.emailVerified;

  return (
    <SettingsPage title={t('profile.title')} onBack={() => navigation.goBack()} keyboard>
      <View style={[styles.avatarRow, { gap: spacing.lg, marginBottom: spacing.xl }]}>
        <Pressable
          onPress={pickAvatar}
          disabled={!MEDIA_PICKING_SUPPORTED}
          accessibilityRole="button"
          accessibilityLabel={t('profile.changePhoto')}>
          {pendingAvatar && avatarPreview ? (
            <Image
              source={{ uri: avatarPreview }}
              style={{ width: avatarSize, height: avatarSize, borderRadius: avatarSize / 2 }}
            />
          ) : (
            <ProfileAvatar
              avatarUrl={user?.avatarUrl}
              displayName={displayName || user?.displayName}
              email={user?.email}
              userId={user?.id}
              size={avatarSize}
            />
          )}
        </Pressable>
        {MEDIA_PICKING_SUPPORTED ? (
          <Button label={t('profile.changePhoto')} variant="secondary" size="small" onPress={pickAvatar} />
        ) : null}
      </View>

      <View style={{ gap: spacing.lg, marginBottom: spacing.xl }}>
        <TextField
          label={t('profile.name')}
          value={displayName}
          onChangeText={setDisplayName}
          autoComplete="name"
        />
        <TextField label={t('profile.status')} value={status} onChangeText={setStatus} />
        <TextField
          label={t('profile.bio')}
          value={bio}
          onChangeText={setBio}
          multiline
          textAlignVertical="top"
        />
      </View>

      <SettingsGroup>
        <ListRow
          icon="at-outline"
          title={t('settings.username')}
          value={user?.username ? `@${user.username}` : t('profile.setUsername')}
          chevron
          onPress={() => navigation.navigate('UsernameSettings')}
        />
        <ListRow
          icon="mail-outline"
          title={t('profile.email')}
          subtitle={user?.email ?? t('profile.notAdded')}
          value={contactState(user?.emailVerified, user?.email)}
        />
        <ListRow
          icon="call-outline"
          title={t('profile.phone')}
          subtitle={user?.phone ?? t('profile.notAdded')}
          value={contactState(user?.phoneVerified, user?.phone)}
          divider={false}
        />
      </SettingsGroup>

      {(!user?.emailVerified || (!user?.phoneVerified && PHONE_SIGN_IN_SUPPORTED)) ? (
        <View style={{ gap: spacing.md, marginBottom: spacing.xl }}>
          <TextField
            label={addingEmail ? t('profile.addEmail') : t('profile.addPhone')}
            value={optionalContact}
            onChangeText={(text) => {
              setOptionalContact(text);
              setLinkSent(false);
              setLinkCode('');
            }}
            autoCapitalize="none"
            keyboardType={addingEmail ? 'email-address' : 'phone-pad'}
            autoComplete={addingEmail ? 'email' : 'tel'}
          />
          {linkSent ? (
            <TextField
              label={t('profile.code')}
              value={linkCode}
              onChangeText={(text) => setLinkCode(text.replace(/\D/g, '').slice(0, 6))}
              keyboardType="number-pad"
              autoComplete="one-time-code"
            />
          ) : null}
          {user?.emailVerified && !user?.phoneVerified ? <RecaptchaSlot /> : null}
          <Button
            label={linkSent ? t('profile.verifyContact') : t('profile.sendCode')}
            variant="secondary"
            fullWidth
            loading={linkLoading}
            onPress={() => {
              void handleLinkContact();
            }}
          />
          {user?.emailVerified && !user?.phoneVerified ? <RecaptchaLegalNote /> : null}
        </View>
      ) : null}

      <SettingsGroup>
        <ListRow
          icon="search-outline"
          title={t('profile.discoverable')}
          divider={false}
          right={
            <Switch
              value={discoverable}
              onValueChange={setDiscoverable}
              accessibilityLabel={t('profile.discoverable')}
            />
          }
        />
      </SettingsGroup>

      <View style={{ gap: spacing.md }}>
        {error ? <Banner tone="error" message={error} /> : null}
        {message ? <Banner tone="success" message={message} /> : null}
        <Button label={t('profile.save')} loading={loading} fullWidth onPress={() => void handleSave()} />
      </View>
    </SettingsPage>
  );
}

const styles = StyleSheet.create({
  avatarRow: { flexDirection: 'row', alignItems: 'center' },
});
