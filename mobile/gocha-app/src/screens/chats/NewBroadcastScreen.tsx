import { useCallback, useState } from 'react';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { ScreenContainer } from '../../components/app/ScreenContainer';
import { Pressable, ScrollView, Text, TextInput, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { formatApiError } from '../../api/formatApiError';
import type { PublicUserProfile } from '../../api/client';
import { CtaButton } from '../../components/brand';
import { MemberPicker } from '../../components/chat/MemberPicker';
import { useChat } from '../../chat/ChatContext';
import type { ChatsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function NewBroadcastScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<ChatsStackParamList>>();
  const { createBroadcast, refreshConversations } = useChat();
  const { theme } = useGochaTheme();
  const insets = useSafeAreaInsets();
  const [name, setName] = useState('');
  const [members, setMembers] = useState<PublicUserProfile[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useFocusEffect(
    useCallback(() => {
      void refreshConversations();
    }, [refreshConversations]),
  );

  function addMember(profile: PublicUserProfile) {
    setMembers((prev) => (prev.some((member) => member.id === profile.id) ? prev : [...prev, profile]));
  }

  function removeMember(userId: number) {
    setMembers((prev) => prev.filter((member) => member.id !== userId));
  }

  async function create() {
    if (!name.trim()) {
      setError('Broadcast name is required.');
      return;
    }
    setLoading(true);
    setError(null);
    try {
      const id = await createBroadcast(
        name.trim(),
        members.map((member) => member.id),
      );
      navigation.replace('ChatDetail', { chatId: id });
    } catch (err) {
      setError(formatApiError(err, 'Could not create broadcast.'));
    } finally {
      setLoading(false);
    }
  }

  return (
    <ScreenContainer>
      <ScrollView
        style={{ flex: 1, backgroundColor: theme.colors.background }}
        contentContainerStyle={[styles.content, { paddingBottom: 40 + insets.bottom }]}>
        <Pressable onPress={() => navigation.goBack()} style={styles.back}>
          <Ionicons name="chevron-back" size={22} color={theme.colors.primaryText} />
          <Text style={{ color: theme.colors.primaryText, fontFamily: theme.typography.sans }}>Chats</Text>
        </Pressable>

        <Text style={[styles.title, { color: theme.colors.cardForeground, fontFamily: theme.typography.serif }]}>
          New broadcast
        </Text>
        <Text style={{ color: theme.colors.mutedForeground, marginBottom: 16 }}>
          Send one message to many people. Each person gets it as a private chat with you. They reply to you, not to the list.
        </Text>

        <TextInput
          value={name}
          onChangeText={setName}
          placeholder="Broadcast name"
          placeholderTextColor={theme.colors.mutedForeground}
          style={[styles.input, { color: theme.colors.cardForeground, borderColor: theme.colors.border }]}
        />

        <MemberPicker
          members={members}
          onAdd={addMember}
          onRemove={removeMember}
          helperText="Each send goes out as a private message. Tap a name to remove them."
        />

        {error ? <Text style={{ color: theme.colors.destructive, marginBottom: 8 }}>{error}</Text> : null}
        <CtaButton label="Create broadcast" loading={loading} onPress={() => void create()} />
      </ScrollView>
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  content: { padding: 16, paddingBottom: 40 },
  back: { flexDirection: 'row', alignItems: 'center', gap: 4, marginBottom: 12 },
  title: { fontSize: 28, marginBottom: 8 },
  input: {
    borderWidth: 1,
    borderRadius: 12,
    paddingHorizontal: 14,
    paddingVertical: 12,
    marginBottom: 16,
  },
});
