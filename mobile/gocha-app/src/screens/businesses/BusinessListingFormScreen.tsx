import { useCallback, useEffect, useRef, useState } from 'react';
import { Image, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { MEDIA_PICKING_SUPPORTED, pickImage as pickImageMedia, toUploadFile } from '../../chat/pickMedia';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import {
  fetchAppMeta,
  fetchBusinessIndustries,
  fetchMyBusinessListings,
  importGoogleBusiness,
  saveBusinessListingDraft,
  submitBusinessListing,
  submitBusinessListingForReview,
  updateBusinessListing,
  uploadBusinessCover,
  uploadBusinessLogo,
  type BusinessIndustry,
  type OwnerBusinessListing,
} from '../../api/client';
import { IndustryPicker } from '../../components/business/IndustryPicker';
import { OpeningHoursEditor } from '../../components/business/OpeningHoursEditor';
import { hoursValid, type HoursRow } from '../../business/aiDraftReview';
import { draftKey } from '../../business/catalogDraft';
import { ScreenContainer } from '../../components/app/ScreenContainer';
import { Banner, Button, ListRow, ScreenHeader, Switch, TextField } from '../../components/ui';
import { AddressAutocompleteField } from '../../components/places/AddressAutocompleteField';
import { isSelectedPlace } from '../../places/addressPlaces';
import { formatApiError } from '../../api/formatApiError';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import type { DiscoverStackParamList, SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';
import { KeyboardSafeView } from '../../components/ui/KeyboardSafeView';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

type FormRoute =
  | RouteProp<DiscoverStackParamList, 'BusinessListingForm'>
  | RouteProp<SettingsStackParamList, 'BusinessListingForm'>;

function normalizeWebsite(url: string): string | undefined {
  const trimmed = url.trim();
  if (!trimmed) {
    return undefined;
  }
  if (/^https?:\/\//i.test(trimmed)) {
    return trimmed;
  }
  return `https://${trimmed}`;
}

type ContactChanges = {
  phone?: string | null;
  email?: string | null;
  opening_hours?: { day: string; opens: string; closes: string }[] | null;
};

type SavedContact = { phone: string; email: string; hours: string };

function hoursKey(rows: { day: string; opens: string; closes: string }[]): string {
  return JSON.stringify(rows.map((row) => [row.day, row.opens.trim(), row.closes.trim()]));
}

function buildPayload(
  name: string,
  category: string,
  description: string,
  address: string,
  noPhysicalAddress: boolean,
  website: string,
  googleUrl: string,
  googlePlaceId: string | null,
  contact: ContactChanges = {},
) {
  return {
    ...contact,
    name: name.trim(),
    category: category || undefined,
    description: description.trim() || undefined,
    address: noPhysicalAddress ? undefined : address.trim() || undefined,
    no_physical_address: noPhysicalAddress,
    website: normalizeWebsite(website),
    google_business_url: googleUrl.trim() || undefined,
    google_place_id: googlePlaceId || undefined,
  };
}

export function BusinessListingFormScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<DiscoverStackParamList>>();
  const route = useRoute<FormRoute>();
  const listingId = route.params?.listingId;
  const aiApplied = route.params?.aiApplied === true;
  const { theme } = useGochaTheme();
  const insets = useSafeAreaInsets();
  const { t } = useLanguage();
  // Load callbacks read the current language without re-running on a switch.
  const tRef = useRef(t);
  tRef.current = t;
  const { user } = useAuth();

  const [savedListingId, setSavedListingId] = useState<number | undefined>(listingId);

  const [name, setName] = useState('');
  const [category, setCategory] = useState('');
  const [description, setDescription] = useState('');
  const [address, setAddress] = useState('');
  const [noPhysicalAddress, setNoPhysicalAddress] = useState(false);
  const [website, setWebsite] = useState('');
  const [googleUrl, setGoogleUrl] = useState('');
  const [googlePlaceId, setGooglePlaceId] = useState<string | null>(null);
  const [coverPreview, setCoverPreview] = useState<string | null>(null);
  const [pendingCover, setPendingCover] = useState<Blob | null>(null);
  const [pendingCoverName, setPendingCoverName] = useState('cover.jpg');
  const [logoPreview, setLogoPreview] = useState<string | null>(null);
  const [pendingLogo, setPendingLogo] = useState<Blob | null>(null);
  const [pendingLogoName, setPendingLogoName] = useState('logo.jpg');
  const [industries, setIndustries] = useState<BusinessIndustry[]>([]);
  const [loading, setLoading] = useState(false);
  const [importing, setImporting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [existing, setExisting] = useState<OwnerBusinessListing | null>(null);
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [hours, setHours] = useState<HoursRow[]>([]);
  // What the server has, so only changed contact details are sent.
  const [savedContact, setSavedContact] = useState<SavedContact>({ phone: '', email: '', hours: '[]' });
  const [aiOffered, setAiOffered] = useState(false);
  const [aiStarting, setAiStarting] = useState(false);

  const loadListing = useCallback(async () => {
    if (!listingId) return;
    const listings = await fetchMyBusinessListings();
    const match = listings.find((item) => item.id === listingId);
    if (!match) {
      setError(tRef.current('businessForm.notFound'));
      return;
    }
    setExisting(match);
    setName(match.name);
    setCategory(match.category ?? '');
    setDescription(match.description ?? '');
    setAddress(match.address ?? '');
    setNoPhysicalAddress(match.noPhysicalAddress);
    setWebsite(match.website ?? '');
    setGoogleUrl(match.googleBusinessUrl ?? '');
    setGooglePlaceId(match.googlePlaceId);
    setCoverPreview(match.coverPhotoUrl);
    setLogoPreview(match.logoPhotoUrl);
    const savedHours = match.openingHours ?? [];
    setPhone(match.phone ?? '');
    setEmail(match.email ?? '');
    setHours(savedHours.map((row) => ({ key: draftKey(), ...row })));
    setSavedContact({ phone: match.phone ?? '', email: match.email ?? '', hours: hoursKey(savedHours) });
  }, [listingId]);

  useEffect(() => {
    fetchBusinessIndustries()
      .then(setIndustries)
      .catch(() => setIndustries([]));
    if (listingId) {
      loadListing().catch(() => setError(tRef.current('businessForm.loadFailed')));
    }
    // aiApplied: back from "Set up with AI" (3-06) with the approved values saved; reload them.
  }, [listingId, loadListing, aiApplied]);

  useEffect(() => {
    fetchAppMeta()
      .then((meta) => setAiOffered(meta.businessAi?.extraction === true))
      .catch(() => setAiOffered(false));
  }, []);

  async function pickImage(kind: 'cover' | 'logo') {
    const picked = await pickImageMedia();
    if (!picked) return;
    const file = await toUploadFile(picked);
    const preview = picked.uri;
    if (kind === 'cover') {
      setPendingCover(file);
      setPendingCoverName(picked.fileName);
      setCoverPreview(preview);
      return;
    }
    setPendingLogo(file);
    setPendingLogoName(picked.fileName);
    setLogoPreview(preview);
  }

  async function autoFillFromGoogle() {
    if (!googleUrl.trim()) {
      setError(t('businessForm.pasteLinkFirst'));
      return;
    }
    setImporting(true);
    setError(null);
    try {
      const imported = await importGoogleBusiness(googleUrl.trim());
      if (imported.name) setName(imported.name);
      if (imported.category) setCategory(imported.category);
      if (imported.description) setDescription(imported.description);
      if (imported.address) setAddress(imported.address);
      setNoPhysicalAddress(imported.noPhysicalAddress);
      if (imported.website) setWebsite(imported.website);
      setGoogleUrl(imported.googleBusinessUrl);
      setGooglePlaceId(imported.googlePlaceId);
      const filledKeys: StringKey[] = [];
      if (imported.name) filledKeys.push('businessForm.fieldName');
      if (imported.category) filledKeys.push('businessForm.fieldIndustry');
      if (imported.description) filledKeys.push('businessForm.fieldDescription');
      if (imported.address) filledKeys.push('businessForm.fieldAddress');
      if (imported.website) filledKeys.push('businessForm.fieldWebsite');
      const filled = filledKeys.map((key) => t(key)).join(', ');
      if (imported.source === 'places_api') {
        setMessage(
          filledKeys.length > 0
            ? t('businessForm.autoFilled').replace('{fields}', filled)
            : t('businessForm.autoFillNothing'),
        );
      } else {
        setMessage(
          filledKeys.length > 0
            ? t('businessForm.filledFromLink').replace('{fields}', filled)
            : t('businessForm.linkUnreadable'),
        );
      }
    } catch (err) {
      setError(formatApiError(err, t('businessForm.linkFailed')));
    } finally {
      setImporting(false);
    }
  }

  async function persistPhotos(id: number): Promise<string | null> {
    const errors: string[] = [];
    if (pendingCover) {
      try {
        await uploadBusinessCover(id, pendingCover, pendingCoverName);
        setPendingCover(null);
      } catch (err) {
        errors.push(formatApiError(err, t('businessForm.coverFailed')));
      }
    }
    if (pendingLogo) {
      try {
        await uploadBusinessLogo(id, pendingLogo, pendingLogoName);
        setPendingLogo(null);
      } catch (err) {
        errors.push(formatApiError(err, t('businessForm.logoFailed')));
      }
    }
    return errors.length > 0 ? errors.join(' ') : null;
  }

  /** Contact details and hours that differ from the saved listing; null when hours are invalid. */
  function contactChanges(): ContactChanges | null {
    const changes: ContactChanges = {};
    if (phone.trim() !== savedContact.phone) changes.phone = phone.trim() || null;
    if (email.trim() !== savedContact.email) changes.email = email.trim() || null;
    if (hoursKey(hours) !== savedContact.hours) {
      if (hours.length > 0 && !hoursValid(hours)) return null;
      changes.opening_hours =
        hours.length === 0 ? null : hours.map((row) => ({ day: row.day, opens: row.opens.trim(), closes: row.closes.trim() }));
    }
    return changes;
  }

  function rememberContact(listing: OwnerBusinessListing) {
    const savedHours = listing.openingHours ?? [];
    setSavedContact({ phone: listing.phone ?? '', email: listing.email ?? '', hours: hoursKey(savedHours) });
  }

  /** "Set up with AI" (3-06): a new listing is saved as a draft first, since the AI works on a listing. */
  async function startAiSetup() {
    if (!user) {
      setError(t('businessForm.signInToSave'));
      return;
    }
    const currentId = activeListingId();
    if (currentId) {
      navigation.navigate('BusinessAiSetup', { listingId: currentId });
      return;
    }
    if (!name.trim()) {
      setError(t('aiSetup.entry.nameFirst'));
      return;
    }
    if (!noPhysicalAddress && address.trim() && !isSelectedPlace(address, googlePlaceId)) {
      setError(t('businessForm.selectAddress'));
      return;
    }
    const contact = contactChanges();
    if (contact === null) {
      setError(t('aiSetup.error.hours'));
      return;
    }
    setAiStarting(true);
    setError(null);
    setMessage(null);
    try {
      const listing = await submitBusinessListing({
        ...buildPayload(name, category, description, address, noPhysicalAddress, website, googleUrl, googlePlaceId, contact),
        submit: false,
      });
      setSavedListingId(listing.id);
      setExisting(listing);
      rememberContact(listing);
      await persistPhotos(listing.id);
      navigation.navigate('BusinessAiSetup', { listingId: listing.id });
    } catch (err) {
      setError(formatApiError(err, t('businessForm.draftFailed')));
    } finally {
      setAiStarting(false);
    }
  }

  function activeListingId(): number | undefined {
    return savedListingId ?? existing?.id ?? listingId;
  }

  async function saveDraft() {
    if (!user) {
      setError(t('businessForm.signInToSave'));
      return;
    }
    if (!name.trim()) {
      setError(t('businessForm.nameRequired'));
      return;
    }
    if (!noPhysicalAddress && address.trim() && !isSelectedPlace(address, googlePlaceId)) {
      setError(t('businessForm.selectAddress'));
      return;
    }
    const contact = contactChanges();
    if (contact === null) {
      setError(t('aiSetup.error.hours'));
      return;
    }
    setLoading(true);
    setError(null);
    setMessage(null);
    try {
      const payload = buildPayload(
        name,
        category,
        description,
        address,
        noPhysicalAddress,
        website,
        googleUrl,
        googlePlaceId,
        contact,
      );
      let listing: OwnerBusinessListing;
      const currentId = activeListingId();
      if (currentId) {
        listing = await saveBusinessListingDraft(currentId, payload);
      } else {
        listing = await submitBusinessListing({ ...payload, submit: false });
        setSavedListingId(listing.id);
      }
      const photoError = await persistPhotos(listing.id);
      setExisting(listing);
      rememberContact(listing);
      setMessage(photoError ? `${t('businessForm.draftSaved')} ${photoError}` : t('businessForm.draftSaved'));
      const routeNames: string[] = navigation.getState()?.routeNames ?? [];
      if (routeNames.includes('MyBusinessListings')) {
        // Only the Settings stack has this route; this screen is typed for the Discover stack.
        (navigation as unknown as NativeStackNavigationProp<SettingsStackParamList>).navigate(
          'MyBusinessListings',
          { tab: 'drafts' },
        );
      }
    } catch (err) {
      setError(formatApiError(err, t('businessForm.draftFailed')));
    } finally {
      setLoading(false);
    }
  }

  async function submitForReview() {
    if (!user) {
      setError(t('businessForm.signInToSubmit'));
      return;
    }
    if (!name.trim()) {
      setError(t('businessForm.nameRequired'));
      return;
    }
    if (!noPhysicalAddress && address.trim() && !isSelectedPlace(address, googlePlaceId)) {
      setError(t('businessForm.selectAddress'));
      return;
    }
    const contact = contactChanges();
    if (contact === null) {
      setError(t('aiSetup.error.hours'));
      return;
    }
    setLoading(true);
    setError(null);
    setMessage(null);
    try {
      const payload = buildPayload(
        name,
        category,
        description,
        address,
        noPhysicalAddress,
        website,
        googleUrl,
        googlePlaceId,
        contact,
      );
      let listing: OwnerBusinessListing;
      const currentId = activeListingId();
      if (currentId) {
        await updateBusinessListing(currentId, payload);
        listing = await submitBusinessListingForReview(currentId);
      } else {
        listing = await submitBusinessListing({ ...payload, submit: true });
        setSavedListingId(listing.id);
      }
      const photoError = await persistPhotos(listing.id);
      setExisting(listing);
      rememberContact(listing);
      setMessage(
        photoError
          ? `${t('businessForm.submitted')} ${photoError}`
          : t('businessForm.submittedNotify'),
      );
    } catch (err) {
      setError(formatApiError(err, t('businessForm.submitFailed')));
    } finally {
      setLoading(false);
    }
  }

  const readOnly =
    existing?.status === 'pending_review' || existing?.status === 'approved';
  const { colors, spacing, radii, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };
  const sectionTitle = [theme.text.title, font, { color: colors.text }];
  const fieldLabel = [theme.text.caption, font, { color: colors.textSecondary }];
  const card = {
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: colors.border,
    borderRadius: radii.card,
    backgroundColor: colors.surface,
  };
  const imageBox = [
    styles.imageBox,
    { borderColor: colors.border, borderRadius: radii.card, backgroundColor: colors.surfaceAlt },
  ];
  const canPick = !readOnly && MEDIA_PICKING_SUPPORTED;

  function imagePlaceholder(icon: 'storefront-outline' | 'image-outline', label: string) {
    return (
      <View style={[styles.placeholder, { gap: spacing.sm, padding: spacing.lg }]}>
        <Ionicons name={icon} size={sizes.iconLg} color={colors.textSecondary} />
        <Text style={fieldLabel}>{label}</Text>
      </View>
    );
  }

  return (
    <ScreenContainer>
      <ScreenHeader
        title={listingId ? t('businessForm.editTitle') : t('businesses.listYourBusiness')}
        onBack={() => navigation.goBack()}
        backLabel={t('common.back')}
      />
      <KeyboardSafeView style={styles.flex}>
      <ScrollView
        keyboardShouldPersistTaps="handled"
        contentContainerStyle={{ padding: spacing.lg, paddingBottom: spacing.lg + insets.bottom }}>
        <View style={[styles.column, { gap: spacing.md }]}>
          <Text style={[theme.text.body, font, { color: colors.textSecondary }]}>
            {t('businessForm.intro')}
          </Text>

          {readOnly ? (
            <Banner
              message={
                existing?.status === 'approved'
                  ? t('businessForm.liveReadOnly')
                  : t('businessForm.pendingReadOnly')
              }
            />
          ) : null}

          {!user ? <Banner tone="warning" message={t('businessForm.signInRequired')} /> : null}

          {aiApplied ? <Banner tone="success" message={t('aiSetup.entry.applied')} /> : null}

          {aiOffered && user && !readOnly ? (
            <View style={[card, { padding: spacing.lg, gap: spacing.sm }]}>
              <View style={[styles.row, { gap: spacing.sm }]}>
                <Ionicons name="sparkles-outline" size={sizes.icon} color={colors.primaryText} />
                <Text accessibilityRole="header" style={sectionTitle}>
                  {t('aiSetup.entry.title')}
                </Text>
              </View>
              <Text style={fieldLabel}>{t('aiSetup.entry.body')}</Text>
              <Button
                fullWidth
                variant="secondary"
                icon="sparkles-outline"
                label={t('aiSetup.entry.button')}
                loading={aiStarting}
                onPress={() => void startAiSetup()}
              />
            </View>
          ) : null}

          <View style={[card, { padding: spacing.lg, gap: spacing.sm }]}>
            <View style={[styles.row, { gap: spacing.sm }]}>
              <Ionicons name="logo-google" size={sizes.icon} color={colors.primaryText} />
              <Text accessibilityRole="header" style={sectionTitle}>
                {t('businessForm.autoFillTitle')}
              </Text>
            </View>
            <Text style={fieldLabel}>{t('businessForm.autoFillBody')}</Text>
            <TextField
              value={googleUrl}
              onChangeText={setGoogleUrl}
              disabled={readOnly}
              placeholder="https://maps.google.com/..."
              accessibilityLabel={t('businessForm.googleLink')}
              autoCapitalize="none"
              autoCorrect={false}
              keyboardType="url"
            />
            {!readOnly ? (
              <Button
                fullWidth
                variant="secondary"
                label={importing ? t('businessForm.readingLink') : t('businessForm.autoFillTitle')}
                loading={importing}
                onPress={() => void autoFillFromGoogle()}
              />
            ) : null}
          </View>

          <Text accessibilityRole="header" style={sectionTitle}>
            {t('businessForm.detailsTitle')}
          </Text>

          <TextField
            label={t('businessForm.nameLabel')}
            value={name}
            onChangeText={setName}
            disabled={readOnly}
          />

          <TextField
            label={t('businessForm.descriptionLabel')}
            value={description}
            onChangeText={setDescription}
            disabled={readOnly}
            placeholder={t('businessForm.descriptionPlaceholder')}
            multiline
          />

          <View style={{ gap: spacing.xs }}>
            <Text style={fieldLabel}>{t('businessForm.industry')}</Text>
            {readOnly ? (
              <Text style={[theme.text.body, font, { color: colors.text }]}>{category || '—'}</Text>
            ) : (
              <IndustryPicker value={category} onChange={setCategory} options={industries} />
            )}
          </View>

          <View style={[card, styles.clip]}>
            <ListRow
              icon="home-outline"
              title={t('businessForm.noPhysicalAddress')}
              divider={false}
              right={
                <Switch
                  value={noPhysicalAddress}
                  accessibilityLabel={t('businessForm.noPhysicalAddress')}
                  onValueChange={(value) => {
                    if (!readOnly) {
                      setNoPhysicalAddress(value);
                      if (value) {
                        setAddress('');
                        setGooglePlaceId(null);
                      }
                    }
                  }}
                />
              }
            />
          </View>

          {!noPhysicalAddress ? (
            <View style={{ gap: spacing.xs }}>
              <Text style={fieldLabel}>{t('businessForm.fieldAddressLabel')}</Text>
              <AddressAutocompleteField
                value={address}
                placeId={googlePlaceId}
                editable={!readOnly}
                onChangeText={(next) => {
                  setAddress(next);
                  setGooglePlaceId(null);
                }}
                onSelect={(place) => {
                  setAddress(place.formattedAddress);
                  setGooglePlaceId(place.placeId);
                }}
              />
            </View>
          ) : null}

          <TextField
            label={t('businessForm.websiteLabel')}
            value={website}
            onChangeText={setWebsite}
            disabled={readOnly}
            placeholder="https://"
            autoCapitalize="none"
            autoCorrect={false}
            keyboardType="url"
          />

          <TextField
            label={t('aiSetup.field.phone')}
            value={phone}
            onChangeText={setPhone}
            disabled={readOnly}
            keyboardType="phone-pad"
            maxLength={32}
          />

          <TextField
            label={t('aiSetup.field.email')}
            value={email}
            onChangeText={setEmail}
            disabled={readOnly}
            keyboardType="email-address"
            autoCapitalize="none"
            autoCorrect={false}
            maxLength={254}
          />

          <View style={{ gap: spacing.xs }}>
            <Text style={fieldLabel}>{t('aiSetup.field.openingHours')}</Text>
            <OpeningHoursEditor rows={hours} onChange={setHours} disabled={readOnly} />
          </View>

          {/* Logo and cover come only from the owner's own upload, never from Google. */}
          {MEDIA_PICKING_SUPPORTED || logoPreview ? (
            <View style={{ gap: spacing.xs }}>
              <Text style={fieldLabel}>{t('businessForm.logoLabel')}</Text>
              <Pressable
                accessibilityRole={canPick ? 'button' : undefined}
                accessibilityLabel={t('businessForm.addLogo')}
                onPress={canPick ? () => void pickImage('logo') : undefined}
                style={[imageBox, styles.logoBox]}>
                {logoPreview ? (
                  <Image source={{ uri: logoPreview }} style={styles.fill} />
                ) : (
                  imagePlaceholder('storefront-outline', t('businessForm.addLogo'))
                )}
              </Pressable>
            </View>
          ) : null}

          {MEDIA_PICKING_SUPPORTED || coverPreview ? (
            <View style={{ gap: spacing.xs }}>
              <Text style={fieldLabel}>{t('businessForm.coverLabel')}</Text>
              <Pressable
                accessibilityRole={canPick ? 'button' : undefined}
                accessibilityLabel={t('businessForm.addCover')}
                onPress={canPick ? () => void pickImage('cover') : undefined}
                style={[imageBox, styles.coverBox]}>
                {coverPreview ? (
                  <Image source={{ uri: coverPreview }} style={styles.fill} />
                ) : (
                  imagePlaceholder('image-outline', t('businessForm.addCover'))
                )}
              </Pressable>
            </View>
          ) : null}

          {error ? <Banner tone="error" message={error} /> : null}
          {message ? <Banner tone="success" message={message} /> : null}

          {!readOnly ? (
            <View style={{ gap: spacing.sm }}>
              <Button
                fullWidth
                label={t('businessForm.submitForReview')}
                loading={loading}
                onPress={() => void submitForReview()}
              />
              <Button
                fullWidth
                variant="secondary"
                label={t('businessForm.saveDraft')}
                loading={loading}
                onPress={() => void saveDraft()}
              />
            </View>
          ) : null}
        </View>
      </ScrollView>
      </KeyboardSafeView>
    </ScreenContainer>
  );
}

// Form column width on a wide web window; logo and cover keep their upload shapes.
const styles = StyleSheet.create({
  flex: { flex: 1 },
  column: { width: '100%', maxWidth: 640, alignSelf: 'center' },
  row: { flexDirection: 'row', alignItems: 'center' },
  clip: { overflow: 'hidden' },
  imageBox: { borderWidth: StyleSheet.hairlineWidth, overflow: 'hidden' },
  logoBox: { width: 120, height: 120 },
  coverBox: { width: '100%', aspectRatio: 2.5 },
  fill: { width: '100%', height: '100%' },
  placeholder: { flex: 1, alignItems: 'center', justifyContent: 'center' },
});
