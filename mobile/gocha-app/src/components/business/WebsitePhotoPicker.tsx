import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { Image, Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { ApiError } from '../../api/client';
import {
  fetchWebsiteImageCandidates,
  importWebsitePhotos,
  photoErrorKey,
  startWebsiteRead,
  toggleCandidate,
  type BusinessPhotoGallery,
  type WebsiteImageCandidate,
  type WebsiteImageCandidates,
} from '../../business/photoApi';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import { Banner, Button, Checkbox, EmptyState, Sheet, Skeleton } from '../ui';

type Props = {
  visible: boolean;
  onClose: () => void;
  listingId: number;
  /** Free places in the gallery; the selection never goes past it. */
  remaining: number;
  /** The rights statement, shared with the photo manager. */
  rights: boolean;
  onRightsChange: (value: boolean) => void;
  onImported: (gallery: BusinessPhotoGallery) => void;
};

const POLL_MS = 3000;

/** Thumbnails only for https: an http image would be mixed content on the web app. */
function canPreview(url: string): boolean {
  return /^https:\/\//i.test(url);
}

function hostOf(url: string): string {
  const match = /^[a-z]+:\/\/([^/?#]+)/i.exec(url);
  return match ? match[1] : url;
}

/**
 * Pick photos from images found on the owner's website (3-07). The candidates
 * come from the latest website read (3-04); the server downloads the picked
 * ones itself, safely, in the background. Google-hosted images are shown but
 * cannot be picked. Thumbnails load straight from the owner's site on this
 * device, so only https previews are drawn.
 */
export function WebsitePhotoPicker({ visible, onClose, listingId, remaining, rights, onRightsChange, onImported }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, radii, sizes } = theme;

  const [data, setData] = useState<WebsiteImageCandidates | null>(null);
  const [loading, setLoading] = useState(false);
  const [selected, setSelected] = useState<string[]>([]);
  const [error, setError] = useState<StringKey | null>(null);
  const [saving, setSaving] = useState(false);
  const [starting, setStarting] = useState(false);
  const [width, setWidth] = useState(0);

  const load = useCallback(async () => {
    try {
      setData(await fetchWebsiteImageCandidates(listingId));
    } catch (err) {
      setError(photoErrorKey(err));
    } finally {
      setLoading(false);
    }
  }, [listingId]);

  useEffect(() => {
    if (!visible) return;
    setSelected([]);
    setError(null);
    setLoading(true);
    void load();
  }, [visible, load]);

  const readStatus = data?.websiteRead?.status;
  const reading = readStatus === 'queued' || readStatus === 'running';
  useEffect(() => {
    if (!visible || !reading) return undefined;
    const timer = setInterval(() => void load(), POLL_MS);
    return () => clearInterval(timer);
  }, [visible, reading, load]);

  async function readWebsite() {
    setStarting(true);
    setError(null);
    try {
      await startWebsiteRead(listingId);
      await load();
    } catch (err) {
      const noWebsite = err instanceof ApiError && err.body.code === 'VALIDATION_ERROR';
      setError(noWebsite ? 'photos.website.noWebsite' : photoErrorKey(err));
    } finally {
      setStarting(false);
    }
  }

  async function add() {
    if (!rights) {
      setError('photos.error.rights');
      return;
    }
    setSaving(true);
    setError(null);
    try {
      onImported(await importWebsitePhotos(listingId, selected, rights));
    } catch (err) {
      setError(photoErrorKey(err));
      void load();
    } finally {
      setSaving(false);
    }
  }

  const candidates = data?.candidates ?? [];
  const columns = width >= 520 ? 4 : 3;
  const gap = spacing.sm;
  const tile = width > 0 ? Math.floor((width - gap * (columns - 1)) / columns) : 0;
  const importAvailable = data?.importAvailable ?? true;

  function renderTile(candidate: WebsiteImageCandidate, index: number) {
    const picked = selected.includes(candidate.url);
    const blocked = !candidate.allowed;
    const disabled = blocked || candidate.imported || !importAvailable || (!picked && selected.length >= remaining);
    const label = candidate.alt?.trim() || t('photos.website.select').replace('{n}', String(index + 1));
    const caption = blocked
      ? candidate.blockedReason === 'google_hosted'
        ? t('photos.website.googleBadge')
        : t('photos.website.blockedBadge')
      : candidate.imported
        ? t('photos.website.added')
        : null;

    return (
      <Pressable
        key={candidate.url}
        accessibilityRole="checkbox"
        accessibilityLabel={caption ? `${label}, ${caption}` : label}
        accessibilityState={{ checked: picked, disabled }}
        disabled={disabled}
        onPress={() => setSelected((prev) => toggleCandidate(prev, candidate.url, remaining))}
        style={({ pressed }) => [
          styles.tile,
          {
            width: tile,
            height: tile,
            borderRadius: radii.control,
            backgroundColor: colors.surfaceAlt,
            borderColor: picked ? colors.primaryText : colors.border,
            borderWidth: picked ? 3 : StyleSheet.hairlineWidth,
            opacity: pressed ? 0.7 : 1,
          },
        ]}>
        {canPreview(candidate.url) && !blocked ? (
          <Image source={{ uri: candidate.url }} style={StyleSheet.absoluteFill} resizeMode="cover" />
        ) : (
          <View style={[styles.center, styles.fill, { padding: spacing.xs, gap: spacing.xs }]}>
            <Ionicons name={blocked ? 'ban-outline' : 'image-outline'} size={sizes.icon} color={colors.textSecondary} />
            <Text numberOfLines={2} style={[theme.text.small, styles.centerText, { color: colors.textSecondary }]}>
              {blocked ? hostOf(candidate.url) : t('photos.website.insecure')}
            </Text>
          </View>
        )}
        {disabled && !picked ? <View style={[StyleSheet.absoluteFill, { backgroundColor: colors.surface, opacity: 0.55 }]} /> : null}
        {caption ? (
          <View style={[styles.caption, { backgroundColor: colors.mediaScrim, paddingVertical: spacing.xs / 2, paddingHorizontal: spacing.xs }]}>
            <Text numberOfLines={1} style={[theme.text.small, styles.centerText, { color: colors.onMedia }]}>
              {caption}
            </Text>
          </View>
        ) : null}
        {picked ? (
          <View style={[styles.check, { backgroundColor: colors.primary, borderRadius: radii.pill, margin: spacing.xs }]}>
            <Ionicons name="checkmark" size={sizes.icon - 4} color={colors.onPrimary} />
          </View>
        ) : null}
      </Pressable>
    );
  }

  let body: ReactNode;
  if (loading && !data) {
    body = (
      <View style={[styles.grid, { gap }]} accessibilityLabel={t('common.loading')} accessibilityState={{ busy: true }}>
        {[0, 1, 2, 3, 4, 5].map((key) => (
          <Skeleton key={key} variant="block" width={tile || 90} height={tile || 90} />
        ))}
      </View>
    );
  } else if (reading) {
    body = (
      <View style={{ gap: spacing.md }}>
        <Banner tone="info" message={t('photos.website.reading')} />
        {candidates.length > 0 ? <View style={[styles.grid, { gap }]}>{candidates.map(renderTile)}</View> : null}
      </View>
    );
  } else if (candidates.length === 0) {
    const failed = readStatus === 'failed';
    body = (
      <EmptyState
        icon="globe-outline"
        title={data?.websiteRead ? (failed ? t('photos.website.readFailed') : t('photos.website.none')) : t('photos.website.noRead')}
        message={data?.websiteRead ? undefined : t('photos.website.noReadBody')}
        actionLabel={importAvailable ? (data?.websiteRead ? t('photos.website.readAgain') : t('photos.website.read')) : undefined}
        onAction={importAvailable && !starting ? () => void readWebsite() : undefined}
      />
    );
  } else {
    body = <View style={[styles.grid, { gap }]}>{candidates.map(renderTile)}</View>;
  }

  return (
    <Sheet
      visible={visible}
      onClose={onClose}
      closeLabel={t('common.close')}
      title={t('photos.website.title')}
      footer={
        candidates.length > 0 ? (
          <View style={{ gap: spacing.sm }}>
            <Checkbox label={t('photos.rights')} checked={rights} onChange={onRightsChange} />
            <Button
              label={t('photos.website.add').replace('{count}', String(selected.length))}
              icon="add"
              fullWidth
              loading={saving}
              disabled={selected.length === 0 || !rights || !importAvailable}
              onPress={() => void add()}
            />
          </View>
        ) : undefined
      }>
      <View style={{ gap: spacing.md, paddingBottom: spacing.lg }}>
        {!importAvailable ? <Banner tone="warning" message={t('photos.website.unavailable')} /> : null}
        {error ? <Banner tone="error" message={t(error)} onDismiss={() => setError(null)} dismissLabel={t('common.close')} /> : null}
        {candidates.length > 0 ? (
          <Text style={[theme.text.caption, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
            {t('photos.website.intro')} {t('photos.website.remaining').replace('{count}', String(Math.max(0, remaining - selected.length)))}
          </Text>
        ) : null}
        <View onLayout={(event) => setWidth(event.nativeEvent.layout.width)}>{body}</View>
        {candidates.length > 0 ? (
          <Text style={[theme.text.small, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
            {t('photos.website.thirdParty')}
          </Text>
        ) : null}
        {candidates.length > 0 && importAvailable && !reading ? (
          <Button
            label={t('photos.website.readAgain')}
            variant="ghost"
            size="small"
            icon="refresh"
            loading={starting}
            onPress={() => void readWebsite()}
          />
        ) : null}
      </View>
    </Sheet>
  );
}

const styles = StyleSheet.create({
  grid: { flexDirection: 'row', flexWrap: 'wrap' },
  tile: { overflow: 'hidden' },
  fill: { flex: 1 },
  center: { alignItems: 'center', justifyContent: 'center' },
  centerText: { textAlign: 'center' },
  caption: { position: 'absolute', bottom: 0, start: 0, end: 0 },
  check: { position: 'absolute', top: 0, end: 0, width: 24, height: 24, alignItems: 'center', justifyContent: 'center' },
});
