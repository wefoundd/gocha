import { Keyboard, Linking, Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { formatFileSize } from '../../chat/attachments';
import { useGochaTheme } from '../../theme';
import type { IconName } from '../ui';

type Props = {
  fileName?: string;
  mimeType?: string;
  fileSize?: number;
  /** The server URL once sent; a local `blob:` or `file://` URI while uploading. */
  mediaUrl?: string;
  caption?: string;
  outgoing: boolean;
};

function extensionOf(fileName: string | undefined): string {
  const match = /\.([A-Za-z0-9]{1,5})$/.exec(fileName ?? '');
  return match ? match[1].toUpperCase() : '';
}

function iconFor(mimeType: string | undefined, extension: string): IconName {
  const type = mimeType ?? '';
  if (type.startsWith('image/')) return 'image-outline';
  if (type.startsWith('video/')) return 'videocam-outline';
  if (type.startsWith('audio/')) return 'musical-notes-outline';
  if (extension === 'ZIP' || extension === 'RAR') return 'archive-outline';
  if (extension === 'XLS' || extension === 'XLSX') return 'grid-outline';
  if (extension === 'PPT' || extension === 'PPTX') return 'easel-outline';
  return 'document-text-outline';
}

/** A document in a chat bubble: icon, name, kind and size. Tapping it opens or downloads the file. */
export function FileAttachment({ fileName, mimeType, fileSize, mediaUrl, caption, outgoing }: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing, radii } = theme;
  const font = { fontFamily: theme.typography.sans };
  const foreground = outgoing ? colors.primaryForeground : colors.cardForeground;
  const subdued = outgoing ? colors.primaryForeground : colors.mutedForeground;

  const name = fileName?.trim() || 'File';
  const extension = extensionOf(fileName);
  const details = [extension, formatFileSize(fileSize)].filter(Boolean).join(' · ');
  // Only a file the server already holds can be opened; a pending upload is still local.
  const openable = Boolean(mediaUrl && /^https?:\/\//i.test(mediaUrl));

  function open() {
    if (openable && mediaUrl) {
      // The browser or the system viewer shows it, or downloads what it cannot show.
      // Drop the composer focus first so the keyboard does not pop back on return.
      Keyboard.dismiss();
      void Linking.openURL(mediaUrl).catch(() => undefined);
    }
  }

  return (
    <View style={{ gap: spacing.sm }}>
      <Pressable
        onPress={open}
        disabled={!openable}
        accessibilityRole="button"
        accessibilityLabel={`Open file ${name}`}
        accessibilityState={{ disabled: !openable }}
        style={[styles.row, { gap: spacing.md }]}>
        <View
          style={[
            styles.iconBox,
            {
              borderRadius: radii.control,
              backgroundColor: outgoing ? 'rgba(255,255,255,0.18)' : colors.background,
            },
          ]}>
          <Ionicons
            name={iconFor(mimeType, extension)}
            size={22}
            color={outgoing ? colors.primaryForeground : colors.primary}
          />
        </View>
        <View style={styles.text}>
          <Text
            numberOfLines={1}
            ellipsizeMode="middle"
            style={[theme.text.body, font, { color: foreground, fontWeight: '600' }]}>
            {name}
          </Text>
          {details ? (
            <Text numberOfLines={1} style={[theme.text.caption, font, { color: subdued, opacity: outgoing ? 0.8 : 1 }]}>
              {details}
            </Text>
          ) : null}
        </View>
        {openable ? <Ionicons name="download-outline" size={20} color={foreground} /> : null}
      </Pressable>
      {caption ? (
        <Text style={[theme.text.body, font, { color: foreground }]}>{caption}</Text>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    minWidth: 200,
    maxWidth: 280,
  },
  iconBox: {
    width: 40,
    height: 40,
    alignItems: 'center',
    justifyContent: 'center',
  },
  text: {
    flex: 1,
    minWidth: 0,
  },
});
