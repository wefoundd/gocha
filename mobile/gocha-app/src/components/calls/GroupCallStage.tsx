import { useEffect, useState } from 'react';
import { StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import type { CallParticipant } from '../../calls/types';
import type { CallVideoRef, RemoteMedia } from '../../calls/media/types';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Avatar } from '../app/Avatar';
import { IconButton, ListRow, Sheet } from '../ui';
import { CallVideoView } from './CallVideoView';

/**
 * Group call layouts (1B-06): an active-speaker view for voice calls and a
 * paged grid for video calls. Only the visible page renders video, so with
 * LiveKit's adaptive stream the hidden tiles cost no download.
 */

type Tile = {
  key: string;
  name: string;
  micOn: boolean;
  speaking: boolean;
  video: CallVideoRef | null;
  self: boolean;
};

/** Tiles per grid page: 4 on phones, 6 on tablets and small windows, 9 on wide web. */
export function gridPageSize(width: number): number {
  if (width >= 1024) return 9;
  if (width >= 700) return 6;
  return 4;
}

function initial(name: string): string {
  return name.trim().slice(0, 1).toUpperCase() || '?';
}

type StageProps = {
  isVideo: boolean;
  remotes: RemoteMedia[];
  participants: CallParticipant[];
  localVideo: CallVideoRef | null;
  mirror: boolean;
  muted: boolean;
  audioOnly: boolean;
};

export function GroupCallStage({ isVideo, remotes, participants, localVideo, mirror, muted, audioOnly }: StageProps) {
  const { t } = useLanguage();
  const nameOf = (userId: number | null) =>
    participants.find((row) => row.userId === userId)?.name || t('calls.unknownPeer');
  const others: Tile[] = remotes.map((remote, index) => ({
    key: String(remote.userId ?? `r${index}`),
    name: nameOf(remote.userId),
    micOn: remote.micOn,
    speaking: remote.speaking,
    video: audioOnly ? null : remote.video,
    self: false,
  }));
  const self: Tile = { key: 'self', name: t('calls.you'), micOn: !muted, speaking: false, video: localVideo, self: true };

  return isVideo ? (
    <VideoGrid tiles={[self, ...others]} mirror={mirror} />
  ) : (
    <SpeakerView tiles={others} />
  );
}

function MicOff({ size }: { size: number }) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  return (
    <Ionicons name="mic-off" size={size} color={theme.colors.destructive} accessibilityLabel={t('calls.muted')} />
  );
}

/** Voice: the loudest person large, everyone else in a row under them. */
function SpeakerView({ tiles }: { tiles: Tile[] }) {
  const { theme } = useGochaTheme();
  const [main, ...rest] = tiles;
  if (!main) return null;
  const ring = (speaking: boolean) => ({
    borderWidth: 3,
    borderRadius: theme.radii.avatar,
    borderColor: speaking ? theme.colors.primary : 'transparent',
    padding: 2,
  });
  const caption = [theme.text.caption, { color: theme.colors.mutedForeground, fontFamily: theme.typography.sans }];
  return (
    <View style={[styles.speaker, { gap: theme.spacing.xl }]}>
      <View style={{ alignItems: 'center', gap: theme.spacing.sm }}>
        <View style={ring(main.speaking)}>
          <Avatar label={initial(main.name)} size={112} />
        </View>
        <View style={[styles.row, { gap: theme.spacing.xs }]}>
          {!main.micOn ? <MicOff size={theme.sizes.icon} /> : null}
          <Text style={[theme.text.title, { color: theme.colors.cardForeground, fontFamily: theme.typography.sans }]}>
            {main.name}
          </Text>
        </View>
      </View>
      {rest.length > 0 ? (
        <View style={[styles.wrap, { gap: theme.spacing.lg, paddingHorizontal: theme.spacing.lg }]}>
          {rest.map((tile) => (
            <View key={tile.key} style={{ alignItems: 'center', gap: theme.spacing.xs, width: 72 }}>
              <View style={ring(tile.speaking)}>
                <Avatar label={initial(tile.name)} size={52} />
              </View>
              <View style={[styles.row, { gap: 2 }]}>
                {!tile.micOn ? <MicOff size={12} /> : null}
                <Text numberOfLines={1} style={caption}>
                  {tile.name}
                </Text>
              </View>
            </View>
          ))}
        </View>
      ) : null}
    </View>
  );
}

/** Video: a grid, one page at a time. */
function VideoGrid({ tiles, mirror }: { tiles: Tile[]; mirror: boolean }) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { width } = useWindowDimensions();
  const size = gridPageSize(width);
  const pages = Math.max(1, Math.ceil(tiles.length / size));
  const [page, setPage] = useState(0);
  useEffect(() => {
    if (page > pages - 1) setPage(pages - 1);
  }, [page, pages]);
  const current = Math.min(page, pages - 1);
  const shown = tiles.slice(current * size, current * size + size);
  const columns = shown.length <= 1 ? 1 : size === 4 || shown.length <= 4 ? 2 : 3;
  const rows = Math.ceil(shown.length / columns);

  return (
    <View style={[styles.grid, { padding: theme.spacing.sm, gap: theme.spacing.sm }]}>
      <View style={[styles.wrap, styles.fill, { gap: theme.spacing.xs }]}>
        {shown.map((tile) => (
          <View
            key={tile.key}
            style={[
              styles.tile,
              {
                width: `${100 / columns - 1}%`,
                height: `${100 / rows - 1}%`,
                borderRadius: theme.radii.card,
                backgroundColor: theme.colors.card,
                borderColor: tile.speaking ? theme.colors.primary : theme.colors.border,
                borderWidth: tile.speaking ? 2 : StyleSheet.hairlineWidth,
              },
            ]}>
            {tile.video ? (
              <CallVideoView video={tile.video} mirror={tile.self && mirror} style={StyleSheet.absoluteFill} />
            ) : (
              <Avatar label={initial(tile.name)} size={64} />
            )}
            <View
              style={[
                styles.label,
                styles.row,
                {
                  gap: theme.spacing.xs,
                  margin: theme.spacing.xs,
                  paddingHorizontal: theme.spacing.sm,
                  borderRadius: theme.radii.pill,
                  backgroundColor: theme.colors.scrim,
                },
              ]}>
              {!tile.micOn ? <MicOff size={12} /> : null}
              <Text
                numberOfLines={1}
                style={[theme.text.caption, { color: theme.colors.primaryForeground, fontFamily: theme.typography.sans }]}>
                {tile.name}
              </Text>
            </View>
          </View>
        ))}
      </View>
      {pages > 1 ? (
        <View style={[styles.row, styles.pager, { gap: theme.spacing.md }]}>
          <IconButton
            icon="chevron-back"
            accessibilityLabel={t('calls.previousPage')}
            onPress={() => setPage(Math.max(0, current - 1))}
            disabled={current === 0}
          />
          <Text style={[theme.text.caption, { color: theme.colors.mutedForeground, fontFamily: theme.typography.sans }]}>
            {`${current + 1} / ${pages}`}
          </Text>
          <IconButton
            icon="chevron-forward"
            accessibilityLabel={t('calls.nextPage')}
            onPress={() => setPage(Math.min(pages - 1, current + 1))}
            disabled={current === pages - 1}
          />
        </View>
      ) : null}
    </View>
  );
}

type SheetProps = {
  visible: boolean;
  onClose: () => void;
  viewerId: number | null;
  participants: CallParticipant[];
  remotes: RemoteMedia[];
  muted: boolean;
};

/** Who is in the call, who is still rung, and who is muted (server list plus media state). */
export function CallParticipantsSheet({ visible, onClose, viewerId, participants, remotes, muted }: SheetProps) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const order = (state: string) => (state === 'accepted' ? 0 : state === 'ringing' ? 1 : 2);
  const rows = participants
    .filter((row) => row.state !== 'invited')
    .slice()
    .sort((a, b) => order(a.state) - order(b.state));
  return (
    <Sheet visible={visible} onClose={onClose} closeLabel={t('calls.close')} title={t('calls.participants')} padded={false}>
      {rows.map((row, index) => {
        const self = row.userId === viewerId;
        const media = remotes.find((remote) => remote.userId === row.userId);
        const micOff = row.state === 'accepted' && (self ? muted : media ? !media.micOn : false);
        const status =
          row.state === 'accepted'
            ? t('calls.stateInCall')
            : row.state === 'ringing'
              ? t('calls.stateRinging')
              : t('calls.stateNotInCall');
        return (
          <ListRow
            key={row.userId}
            title={self ? `${row.name || t('calls.unknownPeer')} (${t('calls.you')})` : row.name || t('calls.unknownPeer')}
            subtitle={status}
            left={<Avatar label={initial(row.name)} size={36} />}
            right={micOff ? <MicOff size={theme.sizes.icon} /> : undefined}
            divider={index < rows.length - 1}
          />
        );
      })}
    </Sheet>
  );
}

const styles = StyleSheet.create({
  speaker: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  row: { flexDirection: 'row', alignItems: 'center' },
  wrap: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'center', alignContent: 'center' },
  fill: { flex: 1 },
  grid: { flex: 1 },
  tile: { overflow: 'hidden', alignItems: 'center', justifyContent: 'center' },
  label: { position: 'absolute', start: 0, bottom: 0, maxWidth: '90%' },
  pager: { justifyContent: 'center' },
});
