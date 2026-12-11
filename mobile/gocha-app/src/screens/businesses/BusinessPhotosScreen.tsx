import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Image, Pressable, StyleSheet, Text, View } from 'react-native';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import Ionicons from '@expo/vector-icons/Ionicons';

import {
  deleteBusinessPhoto,
  fetchBusinessPhotos,
  isImporting,
  photoErrorKey,
  photoReasonKey,
  remainingSlots,
  reorderBusinessPhotos,
  setBusinessCoverPhoto,
  uploadBusinessPhoto,
  type BusinessPhotoGallery,
  type OwnerBusinessPhoto,
} from '../../business/photoApi';
import { moveId } from '../../business/catalogApi';
import { MEDIA_PICKING_SUPPORTED, pickImage, toUploadFile } from '../../chat/pickMedia';
import { SettingsPage } from '../../components/app';
import { WebsitePhotoPicker } from '../../components/business/WebsitePhotoPicker';
import { Banner, Button, Checkbox, EmptyState, ListRow, Sheet, Skeleton } from '../../components/ui';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

const POLL_MS = 3000;

/**
 * The owner's photo manager (3-07): cover and gallery of one listing. Photos
 * come from an upload or from images found on the owner's website; both need
 * the rights statement ticked first (the server refuses without it). Order
 * and cover are changed from a per-photo sheet, so it works the same with
 * touch, mouse, keyboard and screen readers on every platform.
 */
export function BusinessPhotosScreen() {
  const navigation = useNavigation();
  const route = useRoute<RouteProp<SettingsStackParamList, 'BusinessPhotos'>>();
  const { listingId } = route.params;
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, radii, sizes } = theme;

  const [gallery, setGallery] = useState<BusinessPhotoGallery | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [error, setError] = useState<StringKey | null>(null);
  const [notice, setNotice] = useState<StringKey | null>(null);
  const [rights, setRights] = useState(false);
  const [uploading, setUploading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [pickerOpen, setPickerOpen] = useState(false);
  const [selected, setSelected] = useState<OwnerBusinessPhoto | null>(null);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [width, setWidth] = useState(0);

  const load = useCallback(async () => {
    try {
      setGallery(await fetchBusinessPhotos(listingId));
      setLoadError(false);
    } catch {
      setLoadError(true);
    } finally {
      setLoading(false);
    }
  }, [listingId]);

  useFocusEffect(
    useCallback(() => {
      void load();
    }, [load]),
  );

  // While website images download, refresh until they are ready or failed.
  const importing = gallery?.photos.some(isImporting) ?? false;
  useEffect(() => {
    if (!importing) return undefined;
    const timer = setInterval(() => void load(), POLL_MS);
    return () => clearInterval(timer);
  }, [importing, load]);

  async function run(action: () => Promise<BusinessPhotoGallery>) {
    setBusy(true);
    setError(null);
    try {
      setGallery(await action());
      return true;
    } catch (err) {
      setError(photoErrorKey(err));
      void load();
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function upload() {
    if (!rights) {
      setError('photos.error.rights');
      return;
    }
    const picked = await pickImage();
    if (!picked) return;
    setUploading(true);
    setError(null);
    setNotice(null);
    try {
      const file = await toUploadFile(picked);
      setGallery(await uploadBusinessPhoto(listingId, file, picked.fileName, rights));
    } catch (err) {
      setError(photoErrorKey(err));
    } finally {
      setUploading(false);
    }
  }

  function closeSheet() {
    setSelected(null);
    setConfirmDelete(false);
  }

  const photos = gallery?.photos ?? [];
  const ready = photos.filter((photo) => photo.status === 'ready');
  const remaining = remainingSlots(gallery);
  const full = gallery !== null && remaining === 0;
  const counted = photos.filter((photo) => photo.status !== 'failed').length;

  async function move(photo: OwnerBusinessPhoto, delta: -1 | 1) {
    const ids = ready.map((entry) => entry.id);
    const next = moveId(ids, photo.id, delta);
    if (next === ids) return;
    closeSheet();
    await run(() => reorderBusinessPhotos(listingId, next));
  }

  // 3 columns on a phone, 4 from 600 px; square tiles.
  const columns = width >= 600 ? 4 : 3;
  const gap = spacing.sm;
  const tile = width > 0 ? Math.floor((width - gap * (columns - 1)) / columns) : 0;
  const selectedIndex = selected ? ready.findIndex((entry) => entry.id === selected.id) : -1;

  return (
    <SettingsPage title={t('photos.title')} intro={t('photos.intro')} onBack={() => navigation.goBack()}>
      <View style={{ gap: spacing.md, marginBottom: spacing.xl }}>
        {loadError ? (
          <Banner tone="error" message={t('photos.loadFailed')} actionLabel={t('photos.retry')} onAction={() => void load()} />
        ) : null}
        {error ? (
          <Banner tone="error" message={t(error)} onDismiss={() => setError(null)} dismissLabel={t('common.close')} />
        ) : null}
        {notice ? (
          <Banner tone="info" message={t(notice)} onDismiss={() => setNotice(null)} dismissLabel={t('common.close')} />
        ) : null}
        {full ? <Banner tone="warning" message={t('photos.limitReached')} /> : null}

        <View
          style={[
            styles.rights,
            { backgroundColor: colors.surface, borderColor: colors.border, borderRadius: radii.card, paddingHorizontal: spacing.lg, paddingVertical: spacing.xs },
          ]}>
          <Checkbox label={t('photos.rights')} checked={rights} onChange={setRights} testID="photos-rights" />
        </View>

        <View style={{ gap: spacing.sm }}>
          <Button
            label={t('photos.upload')}
            icon="image-outline"
            fullWidth
            loading={uploading}
            disabled={!rights || full || !gallery || !MEDIA_PICKING_SUPPORTED}
            onPress={() => void upload()}
          />
          <Button
            label={t('photos.fromWebsite')}
            icon="globe-outline"
            variant="secondary"
            fullWidth
            disabled={!rights || full || !gallery}
            onPress={() => setPickerOpen(true)}
          />
          {!rights ? (
            <Text style={[theme.text.caption, styles.center, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
              {t('photos.rightsNeeded')}
            </Text>
          ) : null}
        </View>

        {gallery ? (
          <Text style={[theme.text.small, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
            {t('photos.count').replace('{count}', String(counted)).replace('{max}', String(gallery.limits.maxPhotos))}
          </Text>
        ) : null}
      </View>

      <View onLayout={(event) => setWidth(event.nativeEvent.layout.width)}>
        {loading && !gallery ? (
          <View
            style={[styles.grid, { gap }]}
            accessibilityLabel={t('common.loading')}
            accessibilityState={{ busy: true }}>
            {[0, 1, 2].map((key) => (
              <Skeleton key={key} variant="block" width={tile || 100} height={tile || 100} />
            ))}
          </View>
        ) : gallery && photos.length === 0 ? (
          <EmptyState icon="images-outline" title={t('photos.emptyTitle')} message={t('photos.emptyBody')} />
        ) : tile > 0 ? (
          <View style={[styles.grid, { gap }]}>
            {photos.map((photo) => {
              const index = ready.findIndex((entry) => entry.id === photo.id);
              const label =
                photo.status === 'ready'
                  ? (photo.isCover ? t('photos.coverA11y') : t('photos.photoA11y')).replace('{n}', String(index + 1))
                  : photo.status === 'failed'
                    ? t(photoReasonKey(photo.reason))
                    : t('photos.importing');
              return (
                <Pressable
                  key={photo.id}
                  accessibilityRole="button"
                  accessibilityLabel={label}
                  accessibilityHint={photo.status === 'ready' || photo.status === 'failed' ? t('photos.actions') : undefined}
                  disabled={isImporting(photo) || busy}
                  onPress={() => setSelected(photo)}
                  style={({ pressed }) => [
                    styles.tile,
                    {
                      width: tile,
                      height: tile,
                      borderRadius: radii.control,
                      backgroundColor: colors.surfaceAlt,
                      borderColor: photo.isCover ? colors.primaryText : colors.border,
                      borderWidth: photo.isCover ? 2 : StyleSheet.hairlineWidth,
                      opacity: pressed ? 0.7 : 1,
                    },
                  ]}>
                  {photo.url ? (
                    <Image source={{ uri: photo.url }} style={StyleSheet.absoluteFill} accessibilityIgnoresInvertColors />
                  ) : null}
                  {isImporting(photo) ? (
                    <View style={[styles.center, styles.fill, { gap: spacing.xs, padding: spacing.sm }]}>
                      <ActivityIndicator color={colors.primaryText} />
                      <Text numberOfLines={2} style={[theme.text.small, styles.center, { color: colors.textSecondary }]}>
                        {t('photos.importing')}
                      </Text>
                    </View>
                  ) : photo.status === 'failed' ? (
                    <View style={[styles.center, styles.fill, { gap: spacing.xs, padding: spacing.sm }]}>
                      <Ionicons name="alert-circle-outline" size={sizes.icon} color={colors.dangerText} />
                      <Text numberOfLines={3} style={[theme.text.small, styles.center, { color: colors.dangerText }]}>
                        {t(photoReasonKey(photo.reason))}
                      </Text>
                    </View>
                  ) : null}
                  {photo.isCover && photo.status === 'ready' ? (
                    <View
                      style={[
                        styles.badge,
                        { backgroundColor: colors.primary, borderRadius: radii.pill, paddingHorizontal: spacing.sm, margin: spacing.xs },
                      ]}>
                      <Text style={[theme.text.small, { color: colors.onPrimary }]}>{t('photos.cover')}</Text>
                    </View>
                  ) : null}
                </Pressable>
              );
            })}
          </View>
        ) : null}
      </View>

      <Sheet
        visible={selected !== null}
        onClose={closeSheet}
        closeLabel={t('common.close')}
        title={t('photos.actions')}
        padded={false}>
        {selected?.status === 'ready' ? (
          <>
            {!selected.isCover ? (
              <ListRow
                icon="star-outline"
                title={t('photos.setCover')}
                onPress={() => {
                  const photo = selected;
                  closeSheet();
                  void run(() => setBusinessCoverPhoto(listingId, photo.id));
                }}
              />
            ) : null}
            {selectedIndex > 0 ? (
              <ListRow icon="arrow-up-outline" title={t('photos.moveEarlier')} onPress={() => void move(selected, -1)} />
            ) : null}
            {selectedIndex >= 0 && selectedIndex < ready.length - 1 ? (
              <ListRow icon="arrow-down-outline" title={t('photos.moveLater')} onPress={() => void move(selected, 1)} />
            ) : null}
          </>
        ) : null}
        {selected ? (
          <ListRow
            icon="trash-outline"
            destructive
            divider={false}
            title={selected.status === 'failed' ? t('photos.remove') : t('photos.delete')}
            subtitle={confirmDelete ? t('photos.deleteConfirm') : undefined}
            onPress={() => {
              if (selected.status === 'ready' && !confirmDelete) {
                setConfirmDelete(true);
                return;
              }
              const photo = selected;
              closeSheet();
              void run(() => deleteBusinessPhoto(listingId, photo.id));
            }}
          />
        ) : null}
      </Sheet>

      <WebsitePhotoPicker
        visible={pickerOpen}
        onClose={() => setPickerOpen(false)}
        listingId={listingId}
        remaining={remaining}
        rights={rights}
        onRightsChange={setRights}
        onImported={(next) => {
          setGallery(next);
          setPickerOpen(false);
          setNotice('photos.imported');
        }}
      />
    </SettingsPage>
  );
}

const styles = StyleSheet.create({
  rights: { borderWidth: StyleSheet.hairlineWidth },
  grid: { flexDirection: 'row', flexWrap: 'wrap' },
  tile: { overflow: 'hidden' },
  fill: { flex: 1 },
  center: { alignItems: 'center', justifyContent: 'center', textAlign: 'center' },
  badge: { position: 'absolute', top: 0, start: 0 },
});
