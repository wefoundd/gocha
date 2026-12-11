import { useEffect, useState } from 'react';
import {
  Image,
  KeyboardAvoidingView,
  Platform,
  Pressable,
  Text,
  TextInput,
  View,
  StyleSheet,
} from 'react-native';
import { useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import Ionicons from '@expo/vector-icons/Ionicons';

import {
  createMediaStatus,
  createTextStatus,
  fetchUserStatuses,
  updateStatus,
  updateStatusMedia,
} from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import { LoadingShell } from '../../components/app';
import { Banner, Button, TextField } from '../../components/ui';
import { StatusVideo } from '../../components/status/StatusVideo';
import {
  MEDIA_PICKING_SUPPORTED,
  pickImage,
  pickVideo,
  toUploadFile,
  type PickedMedia,
} from '../../chat/pickMedia';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { AppStackParamList } from '../../navigation/types';
import { nextBackground, STATUS_BACKGROUNDS } from '../../status/statusLogic';
import { useGochaTheme } from '../../theme';

async function videoDurationMs(media: PickedMedia): Promise<number | undefined> {
  if (media.durationMs !== undefined) {
    return media.durationMs;
  }
  const uri = media.uri;
  if (typeof document === 'undefined') {
    return undefined;
  }
  return new Promise((resolve) => {
    const video = document.createElement('video');
    video.preload = 'metadata';
    video.onloadedmetadata = () => {
      const ms = Number.isFinite(video.duration) ? Math.round(video.duration * 1000) : undefined;
      resolve(ms);
    };
    video.onerror = () => resolve(undefined);
    video.src = uri;
  });
}

export function StatusComposerScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<AppStackParamList>>();
  const route = useRoute<RouteProp<AppStackParamList, 'StatusComposer'>>();
  const insets = useSafeAreaInsets();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user } = useAuth();
  const itemId = route.params?.itemId;
  const afterSave = route.params?.afterSave ?? (itemId ? 'back' : 'viewer');
  const [mode, setMode] = useState<'text' | 'image' | 'video'>('text');
  const [text, setText] = useState('');
  const [background, setBackground] = useState<string>(STATUS_BACKGROUNDS[0]);
  const [media, setMedia] = useState<PickedMedia | null>(null);
  const [existingMediaUrl, setExistingMediaUrl] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  const [hydrating, setHydrating] = useState(Boolean(itemId));
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!itemId || !user?.id) {
      setHydrating(false);
      return;
    }
    let cancelled = false;
    setHydrating(true);
    fetchUserStatuses(user.id)
      .then((payload) => {
        if (cancelled) return;
        const item = payload.items.find((entry) => entry.id === itemId);
        if (!item) {
          setError(t('status.loadFailed'));
          return;
        }
        setMode(item.type === 'image' || item.type === 'video' ? item.type : 'text');
        setText(item.text ?? '');
        setBackground(item.backgroundColor || STATUS_BACKGROUNDS[0]);
        setExistingMediaUrl(item.mediaUrl);
      })
      .catch((err) => {
        if (!cancelled) {
          setError(formatApiError(err, t('status.loadFailed')));
        }
      })
      .finally(() => {
        if (!cancelled) {
          setHydrating(false);
        }
      });
    return () => {
      cancelled = true;
    };
  }, [itemId, t, user?.id]);

  async function chooseImage() {
    const picked = await pickImage();
    if (!picked) return;
    setMode('image');
    setMedia(picked);
  }

  async function chooseVideo() {
    const picked = await pickVideo();
    if (!picked) return;
    setMode('video');
    setMedia(picked);
  }

  async function publish() {
    const trimmed = text.trim();
    if (mode === 'text' && !trimmed) {
      setError(t('status.textRequired'));
      return;
    }
    if (mode !== 'text' && !media && !existingMediaUrl) {
      setError(t('status.mediaRequired'));
      return;
    }
    if (hydrating) {
      return;
    }
    setLoading(true);
    setError(null);
    try {
      if (itemId) {
        if (mode === 'text') {
          await updateStatus(itemId, { type: 'text', text: trimmed, backgroundColor: background });
        } else if (media) {
          const file = await toUploadFile(media);
          const durationMs = mode === 'video' ? await videoDurationMs(media) : undefined;
          await updateStatusMedia(itemId, {
            file,
            filename: media.fileName,
            type: mode,
            text: trimmed || undefined,
            durationMs,
          });
        } else {
          await updateStatus(itemId, { type: mode, text: trimmed || undefined });
        }
      } else if (mode === 'text') {
        await createTextStatus(trimmed, background);
      } else if (media) {
        const file = await toUploadFile(media);
        const durationMs = mode === 'video' ? await videoDurationMs(media) : undefined;
        await createMediaStatus({
          file,
          filename: media.fileName,
          type: mode,
          text: trimmed || undefined,
          durationMs,
        });
      }
      if (afterSave === 'back' || !user?.id) {
        if (navigation.canGoBack()) {
          navigation.goBack();
        } else {
          navigation.navigate('Main');
        }
      } else {
        navigation.navigate('StatusViewer', { userId: user.id });
      }
    } catch (err) {
      setError(formatApiError(err, itemId ? t('status.updateFailed') : t('status.postFailed')));
    } finally {
      setLoading(false);
    }
  }

  if (hydrating) {
    return <LoadingShell label={t('status.edit')} />;
  }

  const { colors, spacing, sizes, radii } = theme;
  const onColour = mode === 'text';
  // White on the coloured text status; normal text colours on the media screen.
  const fg = onColour ? colors.onMedia : colors.text;
  const font = { fontFamily: theme.typography.sans };

  const tool = (
    key: string,
    icon: 'text' | 'image-outline' | 'videocam-outline' | 'color-palette-outline',
    label: string,
    onPress: () => void,
    selected = false,
  ) => (
    <Pressable
      key={key}
      onPress={onPress}
      accessibilityRole="button"
      accessibilityState={{ selected }}
      style={[styles.tool, { gap: spacing.xs, minWidth: sizes.touch, minHeight: sizes.touch, padding: spacing.xs }]}>
      <Ionicons name={icon} size={sizes.icon} color={fg} />
      <Text style={[theme.text.small, font, { color: fg }]}>{label}</Text>
    </Pressable>
  );

  return (
    <KeyboardAvoidingView
      style={{ flex: 1, backgroundColor: onColour ? background : colors.background }}
      behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <View
        style={[
          styles.top,
          { paddingTop: insets.top + spacing.xs, paddingHorizontal: spacing.xs, paddingBottom: spacing.xs },
        ]}>
        <Pressable
          onPress={() => navigation.goBack()}
          accessibilityRole="button"
          accessibilityLabel={t('common.close')}
          style={[styles.center, { width: sizes.touch, height: sizes.touch }]}>
          <Ionicons name="close" size={sizes.iconLg} color={fg} />
        </Pressable>
        <Text accessibilityRole="header" style={[theme.text.title, font, { color: fg }]}>
          {itemId ? t('status.edit') : t('status.add')}
        </Text>
        <View style={{ width: sizes.touch }} />
      </View>

      <View style={[styles.body, { paddingHorizontal: spacing.xl }]}>
        {mode === 'text' ? (
          <TextInput
            value={text}
            onChangeText={setText}
            placeholder={t('status.textPlaceholder')}
            placeholderTextColor={colors.onMediaSecondary}
            multiline
            maxLength={700}
            accessibilityLabel={t('status.textPlaceholder')}
            style={[theme.text.largeTitle, font, styles.textInput, { color: colors.onMedia }]}
          />
        ) : media || existingMediaUrl ? (
          <View style={{ flex: 1, width: '100%', gap: spacing.md }}>
            {mode === 'image' ? (
              <Image
                source={{ uri: media?.uri ?? existingMediaUrl ?? '' }}
                style={[styles.preview, { borderRadius: radii.card }]}
                resizeMode="contain"
              />
            ) : (
              <StatusVideo uri={media?.uri ?? existingMediaUrl ?? ''} controls caption={media?.fileName} />
            )}
            <TextField
              value={text}
              onChangeText={setText}
              placeholder={t('status.captionPlaceholder')}
              accessibilityLabel={t('status.captionPlaceholder')}
            />
          </View>
        ) : null}
      </View>

      {error ? (
        <View style={{ paddingHorizontal: spacing.lg }}>
          <Banner tone="error" message={error} />
        </View>
      ) : null}

      <View style={[{ paddingHorizontal: spacing.lg, gap: spacing.md, paddingBottom: insets.bottom + spacing.lg }]}>
        <View style={styles.toolRow}>
          {tool('text', 'text', t('status.text'), () => {
            setMode('text');
            setMedia(null);
          }, mode === 'text')}
          {MEDIA_PICKING_SUPPORTED
            ? [
                tool('photo', 'image-outline', t('status.photo'), () => void chooseImage(), mode === 'image'),
                tool('video', 'videocam-outline', t('status.video'), () => void chooseVideo(), mode === 'video'),
              ]
            : null}
          {mode === 'text'
            ? tool('color', 'color-palette-outline', t('status.color'), () =>
                setBackground((value) => nextBackground(value)),
              )
            : null}
        </View>
        <Button
          label={itemId ? t('status.save') : t('status.post')}
          loading={loading}
          fullWidth
          onPress={() => void publish()}
        />
      </View>
    </KeyboardAvoidingView>
  );
}

const styles = StyleSheet.create({
  top: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
  },
  center: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  body: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
  textInput: {
    width: '100%',
    textAlign: 'center',
    minHeight: 160,
  },
  preview: {
    width: '100%',
    flex: 1,
  },
  toolRow: {
    flexDirection: 'row',
    justifyContent: 'space-around',
  },
  tool: {
    alignItems: 'center',
    justifyContent: 'center',
  },
});
