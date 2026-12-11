import { useCallback, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import Ionicons from '@expo/vector-icons/Ionicons';

import {
  ApiError,
  fetchMyBusinessListings,
  fetchMyVerifications,
  uploadBusinessVerification,
  type OwnerBusinessListing,
  type VerificationSubmissionRecord,
} from '../../api/client';
import {
  isAcceptedVerificationFile,
  verificationViewFor,
  type VerificationStatusView,
} from '../../business/verificationState';
import { pickImage, pickPdf, toUploadFile, type PickedMedia } from '../../chat/pickMedia';
import { SettingsGroup, SettingsPage } from '../../components/app/SettingsGroup';
import { Banner, Button, EmptyState, ListRow, SkeletonRow } from '../../components/ui';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';
import { formatIsoDate } from '../../utils/localeDateTime';

const STATUS_KEYS: Record<VerificationStatusView, StringKey> = {
  none: 'verification.status.none',
  pending: 'verification.status.pending',
  verified: 'verification.status.verified',
  rejected: 'verification.status.rejected',
};

/**
 * Business verification (3-03): the owner sends a photo or PDF for admin
 * review, sees the status, and can send a new one after a rejection. The file
 * goes to the private disk; this screen never gets a link back to it.
 */
export function BusinessVerificationScreen() {
  const navigation = useNavigation();
  const route = useRoute<RouteProp<SettingsStackParamList, 'BusinessVerification'>>();
  const { listingId } = route.params;
  const { theme } = useGochaTheme();
  const { t, language } = useLanguage();
  const { colors, spacing, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };

  const [listing, setListing] = useState<OwnerBusinessListing | null>(null);
  const [submissions, setSubmissions] = useState<VerificationSubmissionRecord[]>([]);
  const [loadState, setLoadState] = useState<'loading' | 'ready' | 'missing' | 'error'>('loading');
  const [file, setFile] = useState<PickedMedia | null>(null);
  const [progress, setProgress] = useState<number | null>(null);
  const [message, setMessage] = useState<{ tone: 'error' | 'success'; text: string } | null>(null);

  const load = useCallback(async () => {
    try {
      const [listings, mine] = await Promise.all([fetchMyBusinessListings(), fetchMyVerifications()]);
      const found = listings.find((item) => item.id === listingId) ?? null;
      setListing(found);
      setSubmissions(mine);
      setLoadState(found ? 'ready' : 'missing');
    } catch {
      setLoadState((prev) => (prev === 'ready' ? prev : 'error'));
    }
  }, [listingId]);

  useFocusEffect(
    useCallback(() => {
      void load();
    }, [load]),
  );

  async function choose(kind: 'photo' | 'pdf') {
    setMessage(null);
    const picked = kind === 'photo' ? await pickImage() : await pickPdf();
    if (!picked) return;
    if (!isAcceptedVerificationFile(picked.mimeType, picked.fileName)) {
      setMessage({ tone: 'error', text: t('verification.wrongType') });
      return;
    }
    setFile(picked);
  }

  async function upload() {
    if (!file || progress !== null) return;
    setMessage(null);
    setProgress(0);
    try {
      const body = await toUploadFile(file);
      // Web hands back a real Blob, so the size can be checked before sending.
      const size = typeof (body as Blob).size === 'number' ? (body as Blob).size : undefined;
      if (!isAcceptedVerificationFile(file.mimeType, file.fileName, size)) {
        setMessage({ tone: 'error', text: t('verification.wrongType') });
        return;
      }
      await uploadBusinessVerification(listingId, body, file.fileName, (fraction) =>
        setProgress(Math.round(fraction * 100)),
      );
      setFile(null);
      setMessage({ tone: 'success', text: t('verification.sent') });
    } catch (error) {
      const code = error instanceof ApiError ? error.body.code : undefined;
      if (code === 'VALIDATION_ERROR') {
        setMessage({ tone: 'error', text: t('verification.wrongType') });
      } else if (code !== 'VERIFICATION_PENDING' && code !== 'ALREADY_VERIFIED') {
        setMessage({ tone: 'error', text: t('verification.uploadFailed') });
      }
    } finally {
      setProgress(null);
      // A 409 means the state changed elsewhere; either way show the server's view.
      void load();
    }
  }

  const page = (children: React.ReactNode) => (
    <SettingsPage title={t('verification.title')} onBack={() => navigation.goBack()} intro={t('verification.intro')}>
      {children}
    </SettingsPage>
  );

  if (loadState === 'loading') {
    return page(
      <View accessibilityLabel={t('common.loading')} accessibilityState={{ busy: true }}>
        <SkeletonRow />
        <SkeletonRow />
      </View>,
    );
  }

  if (!listing) {
    return page(
      loadState === 'missing' ? (
        <EmptyState icon="storefront-outline" title={t('business.detail.notFoundTitle')} />
      ) : (
        <EmptyState
          icon="cloud-offline-outline"
          title={t('verification.loadFailed')}
          actionLabel={t('common.tryAgain')}
          onAction={() => {
            setLoadState('loading');
            void load();
          }}
        />
      ),
    );
  }

  const view = verificationViewFor(listing, submissions);
  const sentOn = view.latest?.createdAt
    ? t('verification.lastSent').replace('{date}', formatIsoDate(view.latest.createdAt.slice(0, 10), language))
    : undefined;
  const uploading = progress !== null;

  return page(
    <View style={{ gap: spacing.lg }}>
      <SettingsGroup title={listing.name}>
        <ListRow
          icon="shield-checkmark-outline"
          title={t('verification.statusLabel')}
          value={t(STATUS_KEYS[view.status])}
          subtitle={view.status === 'none' ? undefined : sentOn}
          divider={false}
        />
      </SettingsGroup>

      {view.status === 'pending' ? <Banner tone="info" message={t('verification.pendingBody')} /> : null}
      {view.status === 'verified' ? <Banner tone="success" message={t('verification.verifiedBody')} /> : null}
      {view.status === 'rejected' ? (
        <Banner
          tone="warning"
          title={t('verification.rejectedBody')}
          message={
            view.rejectionReason
              ? t('verification.reason').replace('{reason}', view.rejectionReason)
              : t('verification.fileHelp')
          }
        />
      ) : null}

      {message ? (
        <Banner
          tone={message.tone}
          message={message.text}
          onDismiss={() => setMessage(null)}
          dismissLabel={t('common.close')}
        />
      ) : null}

      {view.canUpload ? (
        <SettingsGroup title={t('verification.document')} footer={t('verification.fileHelp')}>
          <ListRow
            icon={file ? (file.mimeType === 'application/pdf' ? 'document-outline' : 'image-outline') : 'document-attach-outline'}
            title={file ? file.fileName : t('verification.noFile')}
            numberOfLines={1}
            divider={false}
          />
          <View style={[styles.actions, { gap: spacing.sm, padding: spacing.lg, paddingTop: 0 }]}>
            <Button
              variant="secondary"
              size="small"
              icon="image-outline"
              label={t('verification.choosePhoto')}
              disabled={uploading}
              onPress={() => void choose('photo')}
            />
            <Button
              variant="secondary"
              size="small"
              icon="document-outline"
              label={t('verification.choosePdf')}
              disabled={uploading}
              onPress={() => void choose('pdf')}
            />
          </View>
        </SettingsGroup>
      ) : null}

      {view.canUpload ? (
        <View style={{ gap: spacing.sm }}>
          <Button
            fullWidth
            icon="cloud-upload-outline"
            label={t('verification.upload')}
            disabled={!file}
            loading={uploading}
            onPress={() => void upload()}
          />
          {uploading ? (
            <Text accessibilityLiveRegion="polite" style={[theme.text.caption, font, styles.center, { color: colors.textSecondary }]}>
              {t('verification.uploading').replace('{percent}', String(progress))}
            </Text>
          ) : null}
        </View>
      ) : null}

      <View style={[styles.row, { gap: spacing.sm }]}>
        <Ionicons name="lock-closed-outline" size={sizes.icon - 4} color={colors.textSecondary} />
        <Text style={[theme.text.caption, font, styles.flex, { color: colors.textSecondary }]}>
          {t('verification.private')}
        </Text>
      </View>
    </View>,
  );
}

const styles = StyleSheet.create({
  actions: { flexDirection: 'row', flexWrap: 'wrap' },
  row: { flexDirection: 'row', alignItems: 'flex-start' },
  flex: { flex: 1 },
  center: { textAlign: 'center' },
});
