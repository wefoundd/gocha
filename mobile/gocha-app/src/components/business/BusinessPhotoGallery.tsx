import { useState } from 'react';
import { Image, Modal, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import type { PublicBusinessPhoto } from '../../business/photoApi';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { IconButton } from '../ui';
import { useIsRtl } from '../ui/internal';

type Props = {
  /** `listing.photos` from GET /businesses/{slug}; the cover is drawn by the page itself. */
  photos: PublicBusinessPhoto[] | undefined;
};

const THUMB_HEIGHT = 96;

/**
 * The gallery strip on the public business page (3-07): every photo except
 * the cover, in the owner's order. A tap opens a full-screen viewer with
 * previous / next buttons (same on touch, mouse, keyboard and screen readers).
 * Draws nothing when there are no gallery photos.
 */
export function BusinessPhotoGallery({ photos }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const rtl = useIsRtl();
  const insets = useSafeAreaInsets();
  const { colors, spacing, radii } = theme;
  const [open, setOpen] = useState<number | null>(null);

  const gallery = (photos ?? []).filter((photo) => photo.url && !photo.isCover);
  if (gallery.length === 0) {
    return null;
  }

  const count = String(gallery.length);
  const current = open === null ? null : gallery[open];

  return (
    <View>
      <ScrollView
        horizontal
        showsHorizontalScrollIndicator={false}
        contentContainerStyle={{ gap: spacing.sm }}>
        {gallery.map((photo, index) => {
          const ratio = photo.width && photo.height ? photo.width / photo.height : 4 / 3;
          return (
            <Pressable
              key={photo.id}
              accessibilityRole="imagebutton"
              accessibilityLabel={t('photos.public.open').replace('{n}', String(index + 1)).replace('{count}', count)}
              onPress={() => setOpen(index)}
              style={({ pressed }) => [
                styles.thumb,
                {
                  height: THUMB_HEIGHT,
                  width: Math.round(THUMB_HEIGHT * Math.min(Math.max(ratio, 0.75), 1.78)),
                  borderRadius: radii.control,
                  backgroundColor: colors.surfaceAlt,
                  opacity: pressed ? 0.7 : 1,
                },
              ]}>
              <Image source={{ uri: photo.url! }} style={StyleSheet.absoluteFill} accessibilityIgnoresInvertColors />
            </Pressable>
          );
        })}
      </ScrollView>

      <Modal visible={current !== null} transparent={false} animationType="fade" onRequestClose={() => setOpen(null)}>
        <View style={[styles.viewer, { backgroundColor: colors.media, paddingTop: insets.top, paddingBottom: insets.bottom }]}>
          <View style={[styles.bar, { paddingStart: spacing.lg, paddingEnd: spacing.sm }]}>
            <Text style={[theme.text.label, { color: colors.onMedia }]}>
              {open !== null ? t('photos.public.position').replace('{n}', String(open + 1)).replace('{count}', count) : ''}
            </Text>
            <IconButton icon="close" variant="secondary" accessibilityLabel={t('common.close')} onPress={() => setOpen(null)} />
          </View>
          {current?.url ? (
            <Image source={{ uri: current.url }} resizeMode="contain" style={styles.full} accessibilityIgnoresInvertColors />
          ) : null}
          {gallery.length > 1 ? (
            <View style={[styles.bar, { paddingHorizontal: spacing.lg, paddingVertical: spacing.sm }]}>
              <IconButton
                icon={rtl ? 'chevron-forward' : 'chevron-back'}
                variant="secondary"
                accessibilityLabel={t('photos.public.previous')}
                disabled={open === 0}
                onPress={() => setOpen((value) => (value === null ? value : Math.max(0, value - 1)))}
              />
              <IconButton
                icon={rtl ? 'chevron-back' : 'chevron-forward'}
                variant="secondary"
                accessibilityLabel={t('photos.public.next')}
                disabled={open === gallery.length - 1}
                onPress={() => setOpen((value) => (value === null ? value : Math.min(gallery.length - 1, value + 1)))}
              />
            </View>
          ) : null}
        </View>
      </Modal>
    </View>
  );
}

const styles = StyleSheet.create({
  thumb: { overflow: 'hidden' },
  viewer: { flex: 1 },
  bar: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  full: { flex: 1, width: '100%' },
});
