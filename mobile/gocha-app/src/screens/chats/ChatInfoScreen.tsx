import { useCallback, useState } from 'react';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { ScreenContainer } from '../../components/app/ScreenContainer';
import { Pressable, ScrollView, Text, View, StyleSheet, Platform } from 'react-native';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { CompositeNavigationProp, RouteProp } from '@react-navigation/native';
import type { BottomTabNavigationProp } from '@react-navigation/bottom-tabs';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import Ionicons from '@expo/vector-icons/Ionicons';

import { formatApiError } from '../../api/formatApiError';
import type { PublicUserProfile } from '../../api/client';
import {
  fetchUserProfileCards,
  requestProfileCardAccess,
  type ProfileCardSummary,
} from '../../api/client';
import { fetchUserStatuses } from '../../api/client';
import { Avatar, UniversalLoader } from '../../components/app';
import { StatusRing } from '../../components/status/StatusRing';
import { openStatusViewer } from '../../navigation/rootNavigation';
import { statusRingTone } from '../../status/statusLogic';
import { ProfileCardTile } from '../../components/profileCards/ProfileCardTile';
import { DurationPickerSheet } from '../../components/chat/DurationPickerSheet';
import { useChat } from '../../chat/ChatContext';
import { MemberPicker } from '../../components/chat/MemberPicker';
import { profileFromMember } from '../../groups/groupMemberSearch';
import { useAuth } from '../../context/AuthContext';
import { disappearingSettingSummary } from '../../chat/disappearingMessages';
import type { ChatsStackParamList, RootTabParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';
import { useLanguage } from '../../i18n/LanguageContext';

type Navigation = CompositeNavigationProp<
  NativeStackNavigationProp<ChatsStackParamList, 'ChatInfo'>,
  BottomTabNavigationProp<RootTabParamList>
>;

export function ChatInfoScreen() {
  const navigation = useNavigation<Navigation>();
  const route = useRoute<RouteProp<ChatsStackParamList, 'ChatInfo'>>();
  const { theme } = useGochaTheme();
  const insets = useSafeAreaInsets();
  const { t } = useLanguage();
  const chatApi = useChat();
  const { user } = useAuth();
  const chat = chatApi.getChat(route.params.chatId);
  const [cards, setCards] = useState<ProfileCardSummary[] | null>(null);
  const [username, setUsername] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [memberError, setMemberError] = useState<string | null>(null);
  const [memberBusy, setMemberBusy] = useState(false);
  const [hasStatus, setHasStatus] = useState(false);
  const [statusUnseen, setStatusUnseen] = useState(false);
  const [disappearPickerOpen, setDisappearPickerOpen] = useState(false);

  const otherUserId = chat?.otherUserId;

  useFocusEffect(
    useCallback(() => {
      if (!otherUserId) {
        setCards([]);
        return;
      }
      setCards(null);
      setError(null);
      fetchUserProfileCards(otherUserId)
        .then((payload) => {
          setCards(payload.cards);
          setUsername(payload.owner.username);
        })
        .catch((err) => {
          setError(formatApiError(err, 'Could not load profiles.'));
          setCards([]);
        });
      fetchUserStatuses(otherUserId)
        .then((payload) => {
          setHasStatus(payload.items.length > 0);
          setStatusUnseen(payload.items.some((item) => !item.viewed));
        })
        .catch(() => {
          setHasStatus(false);
          setStatusUnseen(false);
        });
    }, [otherUserId]),
  );

  if (!chat) {
    return (
      <ScreenContainer>
        <ScrollView
          style={{ flex: 1, backgroundColor: theme.colors.background }}
          contentContainerStyle={[styles.content, { paddingBottom: 40 + insets.bottom }]}>
          <Pressable onPress={() => navigation.goBack()} style={styles.back}>
            <Ionicons name="chevron-back" size={22} color={theme.colors.primaryText} />
            <Text style={{ color: theme.colors.primaryText, fontFamily: theme.typography.sans, fontSize: 16 }}>
              Chat
            </Text>
          </Pressable>
          <Text style={{ color: theme.colors.mutedForeground }}>Couldn't open this conversation.</Text>
        </ScrollView>
      </ScreenContainer>
    );
  }

  async function handleCardAction(card: ProfileCardSummary) {
    if (card.canView) {
      navigation.navigate('ProfileCardDetail', { cardId: card.id });
      return;
    }
    if (card.accessStatus === 'pending' || card.visibility !== 'request') {
      return;
    }
    setBusyId(card.id);
    setError(null);
    try {
      const next = await requestProfileCardAccess(card.id);
      setCards((prev) => (prev ?? []).map((item) => (item.id === next.id ? { ...item, ...next } : item)));
    } catch (err) {
      setError(formatApiError(err, 'Could not send that request.'));
    } finally {
      setBusyId(null);
    }
  }

  return (
    <ScreenContainer>
      <ScrollView
        style={{ flex: 1, backgroundColor: theme.colors.background }}
        contentContainerStyle={[styles.content, { paddingBottom: 40 + insets.bottom }]}>
        <Pressable onPress={() => navigation.goBack()} style={styles.back}>
          <Ionicons name="chevron-back" size={22} color={theme.colors.primaryText} />
          <Text style={{ color: theme.colors.primaryText, fontFamily: theme.typography.sans, fontSize: 16 }}>
            Chat
          </Text>
        </Pressable>

        <Text
          style={{
            color: theme.colors.cardForeground,
            fontFamily: theme.typography.serif,
            fontSize: 28,
            marginBottom: 16,
          }}>
          {chat.isBroadcast ? 'Broadcast' : chat.isGroup ? 'Group' : 'Profile'}
        </Text>

        <View style={styles.hero}>
          <Pressable
            onPress={() => {
              if (hasStatus && otherUserId) {
                openStatusViewer(otherUserId);
              }
            }}
            accessibilityRole="button">
            <StatusRing tone={statusRingTone(hasStatus, statusUnseen)} size={88}>
              <Avatar label={chat.avatarLabel} color={chat.avatarColor} size={88} />
            </StatusRing>
          </Pressable>
          <Text
            style={{
              color: theme.colors.cardForeground,
              fontFamily: theme.typography.sans,
              fontSize: 22,
              fontWeight: '700',
              marginTop: 12,
            }}>
            {chat.name}
          </Text>
          {chat.isBroadcast ? (
            <Text style={{ color: theme.colors.mutedForeground, marginTop: 4 }}>
              {chat.groupCount ?? 0} recipients
            </Text>
          ) : chat.isGroup ? (
            <Text style={{ color: theme.colors.mutedForeground, marginTop: 4 }}>
              {chat.groupCount ?? 0} members
            </Text>
          ) : username ? (
            <Text style={{ color: theme.colors.mutedForeground, marginTop: 4 }}>@{username}</Text>
          ) : null}

          <View style={styles.actions}>
            <Pressable onPress={() => navigation.navigate('ChatDetail', { chatId: chat.id })} style={styles.action}>
              <View style={[styles.actionCircle, { borderColor: theme.colors.border }]}>
                <Ionicons name="chatbubble-outline" size={22} color={theme.colors.cardForeground} />
              </View>
              <Text style={{ color: theme.colors.mutedForeground, fontSize: 12, marginTop: 6 }}>Message</Text>
            </Pressable>
            {chat.isGroup || chat.isBroadcast || Platform.OS !== 'web' ? null : (
              <Pressable onPress={() => navigation.navigate('CallsTab')} style={styles.action}>
                <View style={[styles.actionCircle, { borderColor: theme.colors.border }]}>
                  <Ionicons name="call-outline" size={22} color={theme.colors.cardForeground} />
                </View>
                <Text style={{ color: theme.colors.mutedForeground, fontSize: 12, marginTop: 6 }}>Call</Text>
              </Pressable>
            )}
          </View>
        </View>

        {chat.isBroadcast ? (
          <>
            <Text style={[styles.section, { color: theme.colors.mutedForeground }]}>RECIPIENTS</Text>
            <MemberPicker
              members={(chat.members ?? [])
                .filter((member) => member.id !== user?.id && member.id !== chat.createdByUserId)
                .map(profileFromMember)}
              onAdd={(profile: PublicUserProfile) => {
                setMemberError(null);
                setMemberBusy(true);
                void chatApi
                  .addBroadcastMember(chat.id, profile.id)
                  .catch((err) => setMemberError(formatApiError(err, 'Could not add that person.')))
                  .finally(() => setMemberBusy(false));
              }}
              onRemove={(userId: number) => {
                setMemberError(null);
                setMemberBusy(true);
                void chatApi
                  .removeBroadcastMember(chat.id, userId)
                  .catch((err) => setMemberError(formatApiError(err, 'Could not remove that person.')))
                  .finally(() => setMemberBusy(false));
              }}
              helperText="Each send goes out as a private message. Tap a name to remove them."
            />
            {memberBusy ? (
              <Text style={{ color: theme.colors.mutedForeground, marginBottom: 8 }}>Updating recipients…</Text>
            ) : null}
            {memberError ? (
              <Text style={{ color: theme.colors.destructive, marginBottom: 8 }}>{memberError}</Text>
            ) : null}
          </>
        ) : null}

        <Text style={[styles.section, { color: theme.colors.mutedForeground, marginTop: 8 }]}>
          CHAT SETTINGS
        </Text>
        <View
          style={[
            styles.settingsCard,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
            },
          ]}>
          <Pressable onPress={() => setDisappearPickerOpen(true)} style={styles.settingsRow}>
            <View style={styles.settingsIcon}>
              <Ionicons name="timer-outline" size={20} color={theme.colors.cardForeground} />
            </View>
            <View style={{ flex: 1 }}>
              <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
                {t('settings.disappearing')}
              </Text>
              <Text
                style={{
                  color: theme.colors.mutedForeground,
                  fontFamily: theme.typography.sans,
                  fontSize: 13,
                  marginTop: 4,
                }}>
                {disappearingSettingSummary(
                  chat.disappearingOverride,
                  chatApi.preferences.defaultDisappearingTimerSec,
                  t,
                )}
              </Text>
            </View>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
        </View>

        <DurationPickerSheet
          visible={disappearPickerOpen}
          title={t('settings.disappearing')}
          showInherit
          inheritLabel={disappearingSettingSummary(
            undefined,
            chatApi.preferences.defaultDisappearingTimerSec,
            t,
          )}
          showOff
          offLabel={t('chat.disappearingOff')}
          onClose={() => setDisappearPickerOpen(false)}
          onSelect={(selection) => chatApi.setDisappearingTimer(chat.id, selection)}
        />

        {otherUserId ? (
          <>
            <Text style={[styles.section, { color: theme.colors.mutedForeground }]}>AVAILABLE PROFILES</Text>
            {cards === null ? (
              <View style={{ paddingVertical: 16, alignItems: 'center' }}>
                <UniversalLoader size={0.3} />
              </View>
            ) : cards.length === 0 ? (
              <Text style={{ color: theme.colors.mutedForeground }}>No profiles to show yet.</Text>
            ) : (
              cards.map((card) => (
                <ProfileCardTile
                  key={card.id}
                  card={card}
                  actionLoading={busyId === card.id}
                  onPressAction={() => void handleCardAction(card)}
                />
              ))
            )}
            {error ? <Text style={{ color: theme.colors.destructive, marginTop: 8 }}>{error}</Text> : null}
          </>
        ) : null}
      </ScrollView>
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  content: { padding: 16, paddingBottom: 40 },
  back: { flexDirection: 'row', alignItems: 'center', gap: 2, marginBottom: 8 },
  hero: { alignItems: 'center', marginBottom: 28 },
  actions: { flexDirection: 'row', gap: 28, marginTop: 18 },
  action: { alignItems: 'center' },
  actionCircle: {
    width: 52,
    height: 52,
    borderRadius: 26,
    borderWidth: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
  section: {
    fontSize: 12,
    letterSpacing: 0.6,
    marginBottom: 12,
  },
  settingsCard: {
    borderWidth: 1,
    marginBottom: 24,
    overflow: 'hidden',
  },
  settingsRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    paddingHorizontal: 14,
    paddingVertical: 14,
  },
  settingsIcon: {
    width: 28,
    alignItems: 'center',
  },
});
