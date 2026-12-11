import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import {
  ApiError,
  fetchAppMeta,
  fetchBusinessIndustries,
  fetchMyBusinessListings,
  type BusinessIndustry,
  type OwnerBusinessListing,
} from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import {
  deleteDraftUpload,
  fetchBusinessDraft,
  fetchDraftUploads,
  fetchLatestBusinessDraft,
  fetchLatestWebsiteRead,
  fetchWebsiteRead,
  startBusinessDraft,
  startWebsiteRead,
  uploadDraftFile,
  type BusinessDraftResult,
  type BusinessDraftRun,
  type DraftUpload,
  type WebsiteRead,
} from '../../business/aiDraftApi';
import {
  draftReasonKey,
  isRunActive,
  normalizeWebsiteUrl,
  websiteReasonKey,
} from '../../business/aiDraftReview';
import { fetchOwnerCatalog, type OwnerCatalog } from '../../business/catalogApi';
import { pickImage, pickPdf, toUploadFile } from '../../chat/pickMedia';
import { SettingsPage } from '../../components/app';
import { AiDraftReview } from '../../components/business/AiDraftReview';
import { Banner, Button, EmptyState, IconButton, SkeletonRow, TextField } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import type { DiscoverStackParamList, SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

type SetupRoute =
  | RouteProp<DiscoverStackParamList, 'BusinessAiSetup'>
  | RouteProp<SettingsStackParamList, 'BusinessAiSetup'>;

type StepState = 'skip' | 'pending' | 'active' | 'done' | 'failed';
type Phase = 'inputs' | 'working' | 'review';
type Failure = { step: 'website' | 'draft'; message: string } | null;
type DoneRun = BusinessDraftRun & { draft: BusinessDraftResult };

const READ_POLL_MS = 3000;
const DRAFT_POLL_MS = 4000;
/** A read of the same address this recent is used again instead of reading the site again. */
const READ_REUSE_MS = 60 * 60 * 1000;
/** Consecutive failed polls before the screen gives up and offers a retry. */
const MAX_POLL_ERRORS = 5;

class Cancelled extends Error {}

const sleep = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

function isDone(run: BusinessDraftRun | null): run is DoneRun {
  return run !== null && run.status === 'done' && !!run.draft && run.appliedAt === null;
}

/**
 * "Set up with AI" (3-06): the owner gives their website and/or menu photos
 * and PDFs, the server reads them (3-04) and drafts a profile and catalog
 * (3-05), then the owner reviews, edits and approves everything in one call.
 * Nothing is public until the listing is submitted and an admin approves it.
 */
export function BusinessAiSetupScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const route = useRoute<SetupRoute>();
  const { listingId } = route.params;
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const tRef = useRef(t);
  tRef.current = t;
  const { user } = useAuth();
  const { colors, spacing, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };
  const aiAllowed = user?.aiFeaturesEnabled === true;

  const [loadState, setLoadState] = useState<'loading' | 'ready' | 'error' | 'missing'>('loading');
  const [listing, setListing] = useState<OwnerBusinessListing | null>(null);
  const [flags, setFlags] = useState({ extraction: false, websiteReader: false });
  const [uploads, setUploads] = useState<DraftUpload[]>([]);
  const [url, setUrl] = useState('');
  const [read, setRead] = useState<WebsiteRead | null>(null);
  const [phase, setPhase] = useState<Phase>('inputs');
  const [websiteStep, setWebsiteStep] = useState<StepState>('skip');
  const [draftStep, setDraftStep] = useState<StepState>('pending');
  const [failure, setFailure] = useState<Failure>(null);
  const [inputError, setInputError] = useState<string | null>(null);
  const [uploadProgress, setUploadProgress] = useState<number | null>(null);
  const [run, setRun] = useState<DoneRun | null>(null);
  const [catalog, setCatalog] = useState<OwnerCatalog | null>(null);
  const [industries, setIndustries] = useState<BusinessIndustry[]>([]);
  const [notice, setNotice] = useState<string | null>(null);

  // Every orchestration carries a token; leaving the screen or starting again cancels the old one.
  const token = useRef(0);
  const alive = useCallback((mine: number) => token.current === mine, []);
  useEffect(
    () => () => {
      token.current += 1;
    },
    [],
  );

  const phaseRef = useRef(phase);
  phaseRef.current = phase;
  // "Start again" shows the inputs even though this finished draft is still there.
  const skipReview = useRef<number | null>(null);

  const openReview = useCallback(
    async (done: DoneRun, mine: number) => {
      const [nextCatalog, nextIndustries] = await Promise.all([
        fetchOwnerCatalog(listingId),
        fetchBusinessIndustries().catch(() => [] as BusinessIndustry[]),
      ]);
      if (!alive(mine)) return;
      setCatalog(nextCatalog);
      setIndustries(nextIndustries);
      setRun(done);
      setPhase('review');
    },
    [alive, listingId],
  );

  const pollDraft = useCallback(
    async (first: BusinessDraftRun, mine: number): Promise<BusinessDraftRun> => {
      let current = first;
      let errors = 0;
      while (isRunActive(current.status)) {
        await sleep(DRAFT_POLL_MS);
        if (!alive(mine)) throw new Cancelled();
        try {
          current = await fetchBusinessDraft(listingId, current.id);
          errors = 0;
        } catch (error) {
          errors += 1;
          if (errors >= MAX_POLL_ERRORS) throw error;
        }
      }
      return current;
    },
    [alive, listingId],
  );

  const draftFailed = useCallback((reason: string | null) => {
    setDraftStep('failed');
    setFailure({ step: 'draft', message: tRef.current(draftReasonKey(reason)) });
  }, []);

  const followDraft = useCallback(
    async (first: BusinessDraftRun, mine: number) => {
      setPhase('working');
      setDraftStep('active');
      const last = await pollDraft(first, mine);
      if (!alive(mine)) return;
      if (isDone(last)) {
        setDraftStep('done');
        await openReview(last, mine);
      } else {
        draftFailed(last.reason);
      }
    },
    [alive, draftFailed, openReview, pollDraft],
  );

  const load = useCallback(async () => {
    const mine = ++token.current;
    setLoadState('loading');
    try {
      const [listings, meta] = await Promise.all([fetchMyBusinessListings(), fetchAppMeta().catch(() => null)]);
      if (!alive(mine)) return;
      const found = listings.find((entry) => entry.id === listingId) ?? null;
      if (!found) {
        setLoadState('missing');
        return;
      }
      setListing(found);
      const next = {
        extraction: meta?.businessAi?.extraction === true,
        websiteReader: meta?.businessAi?.websiteReader === true,
      };
      setFlags(next);
      if (!next.extraction || !aiAllowed) {
        setLoadState('ready');
        return;
      }
      const [latest, files, latestRead] = await Promise.all([
        fetchLatestBusinessDraft(listingId),
        fetchDraftUploads(listingId),
        next.websiteReader ? fetchLatestWebsiteRead(listingId) : Promise.resolve(null),
      ]);
      if (!alive(mine)) return;
      setUploads(files);
      setRead(latestRead);
      setUrl((prev) => prev || found.website || latestRead?.url || '');
      if (isDone(latest) && latest.id !== skipReview.current) {
        // Straight to the review, without showing the inputs first.
        await openReview(latest, mine);
        if (alive(mine)) setLoadState('ready');
        return;
      }
      setLoadState('ready');
      if (latest && isRunActive(latest.status)) {
        setWebsiteStep('skip');
        await followDraft(latest, mine);
      } else if (latest?.status === 'failed') {
        setWebsiteStep('skip');
        setDraftStep('failed');
        setFailure({ step: 'draft', message: tRef.current(draftReasonKey(latest.reason)) });
      }
    } catch (error) {
      if (error instanceof Cancelled || !alive(mine)) return;
      if (phaseRef.current === 'working') {
        // Following a run that was already going when the screen opened.
        setDraftStep('failed');
        setFailure({ step: 'draft', message: formatApiError(error, tRef.current('aiSetup.error.connection')) });
      } else {
        setLoadState((prev) => (prev === 'ready' ? prev : 'error'));
      }
    }
  }, [aiAllowed, alive, followDraft, listingId, openReview]);

  // Load on focus (also after turning AI on in Settings); never while a run is followed or reviewed.
  useFocusEffect(
    useCallback(() => {
      if (phaseRef.current === 'inputs') {
        void load();
      }
    }, [load]),
  );

  async function addFile(kind: 'photo' | 'pdf') {
    setInputError(null);
    const picked = kind === 'photo' ? await pickImage() : await pickPdf();
    if (!picked) return;
    setUploadProgress(0);
    try {
      const file = await toUploadFile(picked);
      const saved = await uploadDraftFile(listingId, file, picked.fileName, (fraction) =>
        setUploadProgress(Math.round(fraction * 100)),
      );
      setUploads((prev) => [...prev, saved]);
    } catch (error) {
      const fileError = error instanceof ApiError ? error.body.errors?.file?.[0] : undefined;
      setInputError(fileError ?? formatApiError(error, t('aiSetup.error.upload')));
    } finally {
      setUploadProgress(null);
    }
  }

  async function removeFile(upload: DraftUpload) {
    setInputError(null);
    try {
      await deleteDraftUpload(listingId, upload.id);
      setUploads((prev) => prev.filter((entry) => entry.id !== upload.id));
    } catch (error) {
      setInputError(formatApiError(error, t('aiSetup.error.upload')));
    }
  }

  async function readWebsite(target: string, mine: number): Promise<WebsiteRead | null> {
    const recent =
      read &&
      read.status === 'done' &&
      normalizeWebsiteUrl(read.url) === target &&
      read.finishedAt !== null &&
      Date.now() - Date.parse(read.finishedAt) < READ_REUSE_MS;
    if (recent) return read;
    let current = (await startWebsiteRead(listingId, target)) ?? (await fetchLatestWebsiteRead(listingId));
    let errors = 0;
    while (current && isRunActive(current.status)) {
      setRead(current);
      await sleep(READ_POLL_MS);
      if (!alive(mine)) throw new Cancelled();
      try {
        current = await fetchWebsiteRead(listingId, current.id);
        errors = 0;
      } catch (error) {
        errors += 1;
        if (errors >= MAX_POLL_ERRORS) throw error;
      }
    }
    setRead(current);
    return current;
  }

  async function create(options: { skipWebsite?: boolean } = {}) {
    const mine = ++token.current;
    const target = flags.websiteReader && !options.skipWebsite ? normalizeWebsiteUrl(url) : '';
    if (target === '' && uploads.length === 0) {
      setInputError(t('aiSetup.error.noInput'));
      return;
    }
    setInputError(null);
    setFailure(null);
    setNotice(null);
    setPhase('working');
    setDraftStep('pending');
    let useWebsite = false;

    if (target !== '') {
      setWebsiteStep('active');
      try {
        const done = await readWebsite(target, mine);
        if (!alive(mine)) return;
        if (!done || done.status !== 'done') {
          setWebsiteStep('failed');
          setFailure({ step: 'website', message: t(websiteReasonKey(done?.reason ?? null)) });
          return;
        }
        setWebsiteStep('done');
        useWebsite = true;
      } catch (error) {
        if (error instanceof Cancelled || !alive(mine)) return;
        setWebsiteStep('failed');
        setFailure({ step: 'website', message: formatApiError(error, t('aiSetup.reason.websiteFailed')) });
        return;
      }
    } else {
      setWebsiteStep('skip');
    }

    setDraftStep('active');
    try {
      const started =
        (await startBusinessDraft(listingId, { website: useWebsite, uploadIds: uploads.map((entry) => entry.id) })) ??
        (await fetchLatestBusinessDraft(listingId));
      if (!alive(mine)) return;
      if (!started) {
        draftFailed(null);
        return;
      }
      await followDraft(started, mine);
    } catch (error) {
      if (error instanceof Cancelled || !alive(mine)) return;
      setDraftStep('failed');
      const code = error instanceof ApiError ? error.body.code : undefined;
      setFailure({
        step: 'draft',
        message:
          code === 'AI_CONSENT_REQUIRED'
            ? t('aiSetup.reason.consent')
            : formatApiError(error, t('aiSetup.reason.draftFailed')),
      });
    }
  }

  function startOver() {
    skipReview.current = run?.id ?? null;
    token.current += 1;
    setRun(null);
    setFailure(null);
    setPhase('inputs');
    void load();
  }

  function openSettings() {
    // The AI switch lives on the Settings home screen, in either stack.
    (navigation.getParent() as NativeStackNavigationProp<Record<string, object | undefined>> | undefined)?.navigate(
      'SettingsTab',
      { screen: 'SettingsHome' },
    );
  }

  /** After approval: the listing, where it is submitted for review as before. */
  function openListing() {
    const routes = navigation.getState()?.routes ?? [];
    const previous = routes[routes.length - 2];
    if (previous?.name === 'BusinessListingForm') {
      navigation.popTo('BusinessListingForm', { listingId, aiApplied: true });
    } else {
      navigation.replace('BusinessListingForm', { listingId, aiApplied: true });
    }
  }

  function openPhotos() {
    const routeNames: string[] = navigation.getState()?.routeNames ?? [];
    if (routeNames.includes('BusinessPhotos')) {
      navigation.navigate('BusinessPhotos', { listingId });
    } else {
      (navigation.getParent() as NativeStackNavigationProp<Record<string, object | undefined>> | undefined)?.navigate(
        'SettingsTab',
        { screen: 'BusinessPhotos', params: { listingId } },
      );
    }
  }

  const page = (children: ReactNode, intro?: string) => (
    <SettingsPage title={t('aiSetup.title')} onBack={() => navigation.goBack()} intro={intro} keyboard>
      <View style={[styles.column, { gap: spacing.lg }]}>{children}</View>
    </SettingsPage>
  );

  if (loadState === 'loading' && phase === 'inputs') {
    return page(
      <View accessibilityLabel={t('common.loading')} accessibilityState={{ busy: true }}>
        <SkeletonRow />
        <SkeletonRow />
        <SkeletonRow />
      </View>,
    );
  }
  if (loadState === 'missing') {
    return page(<EmptyState icon="storefront-outline" title={t('businessForm.notFound')} />);
  }
  if (loadState === 'error') {
    return page(
      <Banner
        tone="error"
        message={t('aiSetup.error.load')}
        actionLabel={t('aiSetup.retry')}
        onAction={() => void load()}
      />,
    );
  }
  if (!aiAllowed) {
    return page(
      <EmptyState
        icon="sparkles-outline"
        title={t('aiSetup.consent.title')}
        message={t('aiSetup.consent.body')}
        actionLabel={t('aiSetup.consent.open')}
        onAction={openSettings}
      />,
    );
  }
  if (!flags.extraction) {
    return page(<EmptyState icon="cloud-offline-outline" title={t('aiSetup.unavailable')} />);
  }

  if (phase === 'review' && run && catalog && listing) {
    return page(
      <AiDraftReview
        listingId={listingId}
        run={run}
        profileEditable={listing.status !== 'pending_review' && listing.status !== 'approved'}
        catalog={catalog}
        industries={industries}
        showPhotosLink={flags.websiteReader}
        onOpenPhotos={openPhotos}
        onApplied={openListing}
        onGone={() => {
          setNotice(t('aiSetup.error.gone'));
          token.current += 1;
          setRun(null);
          setPhase('inputs');
          void load();
        }}
        onStartOver={startOver}
      />,
    );
  }

  const stepRow = (state: StepState, label: string) => {
    if (state === 'skip') return null;
    const icon =
      state === 'done' ? (
        <Ionicons name="checkmark-circle" size={sizes.icon} color={colors.success} />
      ) : state === 'failed' ? (
        <Ionicons name="alert-circle" size={sizes.icon} color={colors.dangerText} />
      ) : state === 'active' ? (
        <ActivityIndicator size="small" color={colors.primaryText} />
      ) : (
        <Ionicons name="ellipse-outline" size={sizes.icon} color={colors.textSecondary} />
      );
    return (
      <View style={[styles.row, { gap: spacing.md, minHeight: sizes.touch }]} accessibilityState={{ busy: state === 'active' }}>
        <View style={[styles.icon, { width: sizes.iconLg }]}>{icon}</View>
        <Text style={[theme.text.body, font, styles.flex, { color: state === 'pending' ? colors.textSecondary : colors.text }]}>
          {label}
        </Text>
      </View>
    );
  };

  const working = phase === 'working';
  const draftLabel: StringKey =
    draftStep === 'active' ? 'aiSetup.step.drafting' : draftStep === 'done' ? 'aiSetup.step.drafted' : 'aiSetup.step.draft';

  return page(
    <>
      {notice ? <Banner tone="warning" message={notice} onDismiss={() => setNotice(null)} dismissLabel={t('common.close')} /> : null}

      {working || failure ? (
        <View style={[styles.card, { borderRadius: theme.radii.card, borderColor: colors.border, backgroundColor: colors.surface, padding: spacing.lg, gap: spacing.xs }]}>
          <Text accessibilityRole="header" style={[theme.text.title, font, { color: colors.text, marginBottom: spacing.xs }]}>
            {t('aiSetup.progress.title')}
          </Text>
          {stepRow(websiteStep, websiteStep === 'done' ? t('aiSetup.step.websiteRead') : t('aiSetup.step.website'))}
          {stepRow(uploads.length > 0 ? (draftStep === 'pending' ? 'pending' : draftStep) : 'skip', t('aiSetup.step.files').replace('{count}', String(uploads.length)))}
          {stepRow(draftStep, t(draftLabel))}
          {working && !failure ? (
            <Text style={[theme.text.caption, font, { color: colors.textSecondary, marginTop: spacing.xs }]}>
              {t('aiSetup.progress.wait')}
            </Text>
          ) : null}
        </View>
      ) : null}

      {failure ? (
        <View style={{ gap: spacing.sm }}>
          <Banner tone="error" title={failure.step === 'website' ? t('aiSetup.failed.website') : t('aiSetup.failed.draft')} message={failure.message} />
          <Button label={t('aiSetup.retry')} icon="refresh" fullWidth onPress={() => void create()} />
          {failure.step === 'website' && uploads.length > 0 ? (
            <Button
              label={t('aiSetup.continueWithoutWebsite')}
              variant="secondary"
              fullWidth
              onPress={() => void create({ skipWebsite: true })}
            />
          ) : null}
        </View>
      ) : null}

      {!working ? (
        <>
          <Text style={[theme.text.body, font, { color: colors.textSecondary }]}>{t('aiSetup.intro')}</Text>
          <Banner tone="info" message={t('aiSetup.notPublic')} />

          {flags.websiteReader ? (
            <View style={{ gap: spacing.sm }}>
              <Text accessibilityRole="header" style={[theme.text.title, font, { color: colors.text }]}>
                {t('aiSetup.website.title')}
              </Text>
              <TextField
                label={t('aiSetup.website.label')}
                value={url}
                onChangeText={setUrl}
                placeholder="https://"
                autoCapitalize="none"
                autoCorrect={false}
                keyboardType="url"
                helperText={t('aiSetup.website.help')}
              />
            </View>
          ) : null}

          <View style={{ gap: spacing.sm }}>
            <Text accessibilityRole="header" style={[theme.text.title, font, { color: colors.text }]}>
              {t('aiSetup.files.title')}
            </Text>
            <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>{t('aiSetup.files.help')}</Text>
            {uploads.length > 0 ? (
              <View style={[styles.card, { borderRadius: theme.radii.card, borderColor: colors.border, backgroundColor: colors.surface }]}>
                {uploads.map((upload, index) => {
                  const label =
                    upload.kind === 'pdf'
                      ? t('aiSetup.files.pdf').replace('{count}', String(upload.pages))
                      : t('aiSetup.files.photo');
                  return (
                    <View
                      key={upload.id}
                      style={[
                        styles.row,
                        { gap: spacing.md, paddingStart: spacing.lg, minHeight: sizes.touch + spacing.sm },
                        index > 0 ? { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: colors.border } : null,
                      ]}>
                      <Ionicons
                        name={upload.kind === 'pdf' ? 'document-text-outline' : 'image-outline'}
                        size={sizes.icon}
                        color={colors.textSecondary}
                      />
                      <Text style={[theme.text.body, font, styles.flex, { color: colors.text }]}>
                        {label} · {Math.max(1, Math.round(upload.bytes / 1024))} KB
                      </Text>
                      <IconButton
                        icon="close"
                        variant="ghost"
                        accessibilityLabel={t('aiSetup.files.remove').replace('{name}', label)}
                        onPress={() => void removeFile(upload)}
                      />
                    </View>
                  );
                })}
              </View>
            ) : null}
            <View style={[styles.wrap, { gap: spacing.sm }]}>
              <Button
                label={t('aiSetup.files.addPhoto')}
                variant="secondary"
                size="small"
                icon="image-outline"
                disabled={uploadProgress !== null}
                onPress={() => void addFile('photo')}
              />
              <Button
                label={t('aiSetup.files.addPdf')}
                variant="secondary"
                size="small"
                icon="document-outline"
                disabled={uploadProgress !== null}
                onPress={() => void addFile('pdf')}
              />
            </View>
            {uploadProgress !== null ? (
              <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
                {t('aiSetup.files.uploading').replace('{percent}', String(uploadProgress))}
              </Text>
            ) : null}
          </View>

          {inputError ? <Banner tone="error" message={inputError} /> : null}
          {!failure ? (
            <Button
              label={t('aiSetup.create')}
              icon="sparkles-outline"
              fullWidth
              disabled={uploadProgress !== null}
              onPress={() => void create()}
            />
          ) : null}
        </>
      ) : null}
    </>,
  );
}

const styles = StyleSheet.create({
  column: { width: '100%', maxWidth: 640, alignSelf: 'center' },
  row: { flexDirection: 'row', alignItems: 'center' },
  wrap: { flexDirection: 'row', flexWrap: 'wrap' },
  flex: { flex: 1 },
  icon: { alignItems: 'center' },
  card: { borderWidth: StyleSheet.hairlineWidth, overflow: 'hidden' },
});
