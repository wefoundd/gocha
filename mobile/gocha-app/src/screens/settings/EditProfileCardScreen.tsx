import { useEffect, useState } from 'react';
import { Image, Pressable, StyleSheet, Text, View } from 'react-native';
import { MEDIA_PICKING_SUPPORTED, pickImage, toUploadFile } from '../../chat/pickMedia';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useNavigation, useRoute } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import type { RouteProp } from '@react-navigation/native';

import { formatApiError } from '../../api/formatApiError';
import {
  createProfileCard,
  deleteProfileCard,
  fetchProfileCard,
  globalSearch,
  grantProfileCardAccess,
  updateProfileCard,
  uploadProfileCardPhoto,
  type ProfileCardBody,
  type ProfileCardType,
  type ProfileCardVisibility,
  type PublicUserProfile,
} from '../../api/client';
import { copyText } from '../../utils/copyText';
import { ConfirmDialog, LoadingShell, SettingsGroup, SettingsPage } from '../../components/app';
import { Banner, Button, ListRow, SegmentedControl, TextField } from '../../components/ui';
import { AddressAutocompleteField } from '../../components/places/AddressAutocompleteField';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { isSelectedPlace } from '../../places/addressPlaces';
import { profileCardTypeKeys } from '../../profileCards/profileCardMeta';
import { profileCardShareUrl } from '../../profileCards/shareUrl';
import { openPublicProfileCard } from '../../navigation/rootNavigation';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

const VISIBILITY_OPTIONS: { value: ProfileCardVisibility; label: StringKey; hint: StringKey }[] = [
  { value: 'public', label: 'editCard.public', hint: 'editCard.publicHint' },
  { value: 'request', label: 'editCard.request', hint: 'editCard.requestHint' },
  { value: 'private', label: 'editCard.private', hint: 'editCard.privateHint' },
];

export function EditProfileCardScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const route = useRoute<RouteProp<SettingsStackParamList, 'EditProfileCard'>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const cardId = route.params?.cardId;
  const initialType = route.params?.type ?? 'custom';

  const [loading, setLoading] = useState(Boolean(cardId));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [confirmDelete, setConfirmDelete] = useState(false);

  const [type, setType] = useState<ProfileCardType>(initialType);
  const [title, setTitle] = useState('');
  const [slug, setSlug] = useState('');
  const [headline, setHeadline] = useState('');
  const [visibility, setVisibility] = useState<ProfileCardVisibility>('request');
  const [body, setBody] = useState<ProfileCardBody>({});
  const [photoUrl, setPhotoUrl] = useState<string | null>(null);
  const [pendingPhoto, setPendingPhoto] = useState<{ file: Blob; name: string } | null>(null);

  const [locationPlaceId, setLocationPlaceId] = useState<string | null>(null);
  const [savedLocation, setSavedLocation] = useState('');
  const [shareQuery, setShareQuery] = useState('');
  const [shareResults, setShareResults] = useState<PublicUserProfile[]>([]);
  const [sharing, setSharing] = useState(false);

  useEffect(() => {
    if (!cardId) {
      setTitle(t(profileCardTypeKeys(initialType).label));
      return;
    }

    fetchProfileCard(cardId)
      .then((card) => {
        setType(card.type);
        setTitle(card.title);
        setSlug(card.slug ?? '');
        setHeadline(card.headline ?? '');
        setVisibility(card.visibility);
        setBody(card.body ?? {});
        setSavedLocation(card.body?.location ?? '');
        setLocationPlaceId(null);
        setPhotoUrl(card.photoUrl);
      })
      .catch((err) => setError(formatApiError(err, t('editCard.loadFailed'))))
      .finally(() => setLoading(false));
  }, [cardId, initialType, t]);

  useEffect(() => {
    const trimmed = shareQuery.trim();
    if (trimmed.length < 2) {
      setShareResults([]);
      return;
    }
    const handle = setTimeout(() => {
      globalSearch(trimmed)
        .then((payload) => setShareResults(payload.people.slice(0, 8)))
        .catch(() => setShareResults([]));
    }, 250);
    return () => clearTimeout(handle);
  }, [shareQuery]);

  function patchBody(patch: Partial<ProfileCardBody>) {
    setBody((prev) => ({ ...prev, ...patch }));
  }

  async function pickPhoto() {
    const picked = await pickImage();
    if (!picked) return;
    setPendingPhoto({ file: await toUploadFile(picked), name: picked.fileName });
    setPhotoUrl(picked.uri);
  }

  async function save() {
    const location = (body.location ?? '').trim();
    if (location && location !== savedLocation.trim() && !isSelectedPlace(location, locationPlaceId)) {
      setError(t('editCard.pickAddress'));
      return;
    }
    setSaving(true);
    setError(null);
    setMessage(null);
    try {
      const payload = {
        type,
        title: title.trim() || undefined,
        slug: slug.trim() || undefined,
        headline: headline.trim() || undefined,
        visibility,
        body,
      };
      const saved = cardId
        ? await updateProfileCard(cardId, payload)
        : await createProfileCard(payload);

      if (pendingPhoto) {
        await uploadProfileCardPhoto(saved.id, pendingPhoto.file, pendingPhoto.name);
        setPendingPhoto(null);
      }

      setMessage(t('profile.saved'));
      setSlug(saved.slug ?? slug);
      if (!cardId) {
        navigation.replace('EditProfileCard', { cardId: saved.id });
      }
    } catch (err) {
      setError(formatApiError(err, t('editCard.saveFailed')));
    } finally {
      setSaving(false);
    }
  }

  async function shareWith(user: PublicUserProfile) {
    if (!cardId) {
      setError(t('editCard.saveBeforeShare'));
      return;
    }
    setSharing(true);
    setError(null);
    try {
      await grantProfileCardAccess(cardId, user.id);
      setMessage(t('editCard.shared').replace('{name}', user.displayName));
      setShareQuery('');
      setShareResults([]);
    } catch (err) {
      setError(formatApiError(err, t('editCard.shareFailed')));
    } finally {
      setSharing(false);
    }
  }

  async function remove() {
    if (!cardId) return;
    try {
      await deleteProfileCard(cardId);
      navigation.navigate('ProfileCards');
    } catch (err) {
      setError(formatApiError(err, t('editCard.deleteFailed')));
    }
  }

  if (loading) {
    return <LoadingShell label={t('editCard.loading')} />;
  }

  const { colors, sizes, spacing } = theme;
  const photoSize = sizes.avatarLg * 2;
  const copiedLabel = t('profileCards.copied');
  const locationField = (
    <View style={{ gap: spacing.xs }}>
      <FieldLabel label={t('editCard.location')} />
      <AddressAutocompleteField
        value={body.location ?? ''}
        placeId={locationPlaceId}
        types="geocode"
        placeholder={t('editCard.locationPlaceholder')}
        onChangeText={(value) => {
          setLocationPlaceId(null);
          patchBody({ location: value });
        }}
        onSelect={(place) => {
          setLocationPlaceId(place.placeId);
          setSavedLocation(place.formattedAddress);
          patchBody({ location: place.formattedAddress });
        }}
      />
    </View>
  );
  const field = (label: StringKey, key: keyof ProfileCardBody, extra?: object) => (
    <TextField
      label={t(label)}
      value={body[key] ?? ''}
      onChangeText={(value) => patchBody({ [key]: value })}
      {...extra}
    />
  );

  return (
    <SettingsPage
      title={cardId ? title || t('editCard.edit') : t('editCard.new')}
      onBack={() => navigation.goBack()}
      keyboard>
      <Pressable
        onPress={pickPhoto}
        disabled={!MEDIA_PICKING_SUPPORTED}
        accessibilityRole="button"
        accessibilityLabel={t('editCard.addPhoto')}
        style={[styles.photoWrap, { gap: spacing.sm, marginBottom: spacing.xl }]}>
        {photoUrl ? (
          <Image
            source={{ uri: photoUrl }}
            style={{ width: photoSize, height: photoSize, borderRadius: photoSize / 2 }}
          />
        ) : (
          <View
            style={[
              styles.center,
              {
                width: photoSize,
                height: photoSize,
                borderRadius: photoSize / 2,
                backgroundColor: colors.surfaceAlt,
              },
            ]}>
            <Ionicons name="camera-outline" size={sizes.iconLg} color={colors.textSecondary} />
          </View>
        )}
        {MEDIA_PICKING_SUPPORTED ? (
          <Text style={[theme.text.label, { color: colors.primaryText, fontFamily: theme.typography.sans }]}>
            {t('editCard.addPhoto')}
          </Text>
        ) : null}
      </Pressable>

      <View style={{ gap: spacing.lg, marginBottom: spacing.xl }}>
        <TextField
          label={t('editCard.title')}
          value={title}
          onChangeText={setTitle}
          placeholder={t('editCard.titlePlaceholder')}
        />
        <TextField
          label={t('editCard.headline')}
          value={headline}
          onChangeText={setHeadline}
          placeholder={t('editCard.headlinePlaceholder')}
        />

        {cardId && slug ? (
          <View style={{ gap: spacing.sm }}>
            <TextField
              label={t('editCard.link')}
              value={slug}
              onChangeText={setSlug}
              autoCapitalize="none"
              autoCorrect={false}
              helperText={profileCardShareUrl(slug)}
            />
            <View style={[styles.row, { gap: spacing.sm }]}>
              <Button
                label={message === copiedLabel ? copiedLabel : t('profileCards.copyLink')}
                icon={message === copiedLabel ? 'checkmark' : 'copy-outline'}
                variant="secondary"
                size="small"
                onPress={() => {
                  void copyText(profileCardShareUrl(slug)).then((ok) => {
                    if (ok) setMessage(copiedLabel);
                  });
                }}
              />
              <Button
                label={t('editCard.viewPage')}
                icon="open-outline"
                variant="secondary"
                size="small"
                onPress={() => openPublicProfileCard(slug)}
              />
            </View>
          </View>
        ) : null}

        {type === 'professional' ? (
          <>
            {field('editCard.company', 'company')}
            {field('editCard.role', 'role')}
            {locationField}
            {field('editCard.skills', 'skills', { placeholder: t('editCard.skillsPlaceholder') })}
            {field('editCard.website', 'website', { autoCapitalize: 'none' })}
          </>
        ) : null}

        {type === 'match' ? (
          <>
            {locationField}
            {field('editCard.lookingFor', 'lookingFor')}
            {field('editCard.interests', 'interests')}
          </>
        ) : null}

        {type === 'custom' ? field('editCard.details', 'details', { multiline: true }) : null}

        {field('editCard.about', 'about', { multiline: true, textAlignVertical: 'top' })}

        <View style={{ gap: spacing.sm }}>
          <FieldLabel label={t('editCard.visibility')} />
          <SegmentedControl
            accessibilityLabel={t('editCard.visibility')}
            value={visibility}
            onChange={setVisibility}
            options={VISIBILITY_OPTIONS.map((option) => ({ value: option.value, label: t(option.label) }))}
          />
          <Text style={[theme.text.caption, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
            {t(VISIBILITY_OPTIONS.find((option) => option.value === visibility)?.hint ?? 'editCard.requestHint')}
          </Text>
        </View>

        {cardId ? (
          <TextField
            label={t('editCard.shareWith')}
            icon="search-outline"
            value={shareQuery}
            onChangeText={setShareQuery}
            placeholder={t('editCard.searchPerson')}
            autoCapitalize="none"
          />
        ) : null}
      </View>

      {cardId && shareResults.length > 0 ? (
        <SettingsGroup>
          {shareResults.map((person, index) => (
            <ListRow
              key={person.id}
              title={person.displayName}
              value={t('editCard.share')}
              disabled={sharing}
              divider={index < shareResults.length - 1}
              onPress={() => void shareWith(person)}
            />
          ))}
        </SettingsGroup>
      ) : null}

      <View style={{ gap: spacing.md, marginBottom: spacing.xl }}>
        {error ? <Banner tone="error" message={error} /> : null}
        {message && message !== copiedLabel ? <Banner tone="success" message={message} /> : null}
        <Button
          label={cardId ? t('common.save') : t('editCard.create')}
          loading={saving}
          fullWidth
          onPress={() => void save()}
        />
      </View>

      {cardId ? (
        <SettingsGroup>
          <ListRow
            icon="trash-outline"
            title={t('editCard.delete')}
            destructive
            divider={false}
            onPress={() => setConfirmDelete(true)}
          />
        </SettingsGroup>
      ) : null}

      <ConfirmDialog
        visible={confirmDelete}
        title={t('editCard.deleteTitle')}
        message={t('editCard.deleteBody')}
        confirmLabel={t('common.delete')}
        destructive
        onCancel={() => setConfirmDelete(false)}
        onConfirm={() => void remove()}
      />
    </SettingsPage>
  );
}

function FieldLabel({ label }: { label: string }) {
  const { theme } = useGochaTheme();
  return (
    <Text style={[theme.text.caption, { color: theme.colors.textSecondary, fontFamily: theme.typography.sans }]}>
      {label}
    </Text>
  );
}

const styles = StyleSheet.create({
  photoWrap: { alignItems: 'center', alignSelf: 'center' },
  center: { alignItems: 'center', justifyContent: 'center' },
  row: { flexDirection: 'row', flexWrap: 'wrap' },
});
