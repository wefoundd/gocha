import { useCallback, useEffect, useState } from 'react';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { ScreenContainer } from '../../components/app/ScreenContainer';
import { Pressable, ScrollView, Text, TextInput, View, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { SettingsToggleRow } from '../../components/app';
import { CtaButton } from '../../components/brand';
import { AddressAutocompleteField } from '../../components/places/AddressAutocompleteField';
import { isSelectedPlace } from '../../places/addressPlaces';
import {
  ApiError,
  approveCommunityGroupJoinRequest,
  declineCommunityGroupJoinRequest,
  fetchMyCommunityGroups,
  updateCommunityGroup,
  type CommunityGroupRecord,
  type GroupJoinRequest,
} from '../../api/client';
import type { ChatsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function GroupSettingsScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<ChatsStackParamList>>();
  const route = useRoute<RouteProp<ChatsStackParamList, 'GroupSettings'>>();
  const { theme } = useGochaTheme();
  const insets = useSafeAreaInsets();
  const [group, setGroup] = useState<CommunityGroupRecord | null>(null);
  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [isPublic, setIsPublic] = useState(false);
  const [showInAroundMe, setShowInAroundMe] = useState(false);
  const [address, setAddress] = useState('');
  const [placeId, setPlaceId] = useState<string | null>(null);
  const [city, setCity] = useState<string | null>(null);
  const [region, setRegion] = useState<string | null>(null);
  const [latitude, setLatitude] = useState<number | null>(null);
  const [longitude, setLongitude] = useState<number | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [joinBusyId, setJoinBusyId] = useState<number | null>(null);

  const load = useCallback(async () => {
    const groups = await fetchMyCommunityGroups();
    const match = groups.find((item) => item.id === route.params.groupId);
    if (!match) {
      setError('Group not found.');
      return;
    }
    setGroup(match);
    setName(match.name);
    setDescription(match.description ?? '');
    setIsPublic(match.privacy === 'public');
    setShowInAroundMe(match.showInAroundMe);
    setAddress(match.address ?? '');
    setPlaceId(match.googlePlaceId ?? null);
    setCity(match.city ?? null);
    setRegion(match.state ?? null);
    setLatitude(match.latitude ?? null);
    setLongitude(match.longitude ?? null);
  }, [route.params.groupId]);

  useEffect(() => {
    load().catch(() => setError('Could not load group.'));
  }, [load]);

  function handleAroundMeToggle(value: boolean) {
    setShowInAroundMe(value);
    if (value) {
      setIsPublic(true);
    }
    if (!value) {
      setAddress('');
      setPlaceId(null);
      setCity(null);
      setRegion(null);
      setLatitude(null);
      setLongitude(null);
    }
  }

  async function decideJoin(requestId: number, decision: 'approve' | 'decline') {
    if (!group) return;
    setJoinBusyId(requestId);
    setError(null);
    try {
      const payload =
        decision === 'approve'
          ? await approveCommunityGroupJoinRequest(group.id, requestId)
          : await declineCommunityGroupJoinRequest(group.id, requestId);
      setGroup(payload.group);
      setMessage(decision === 'approve' ? 'Member approved.' : 'Request declined.');
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not update join request.');
    } finally {
      setJoinBusyId(null);
    }
  }

  async function save() {
    if (!group || !name.trim()) return;
    if (showInAroundMe && !isSelectedPlace(address, placeId)) {
      setError('Select a suggested Google address for Around Me.');
      return;
    }
    setLoading(true);
    setError(null);
    setMessage(null);
    try {
      const updated = await updateCommunityGroup(group.id, {
        name: name.trim(),
        description: description.trim() || undefined,
        privacy: isPublic ? 'public' : 'private',
        showInAroundMe,
        address: showInAroundMe ? address.trim() : undefined,
        city: showInAroundMe ? city ?? undefined : undefined,
        state: showInAroundMe ? region ?? undefined : undefined,
        googlePlaceId: showInAroundMe ? placeId : undefined,
        latitude: showInAroundMe ? latitude : undefined,
        longitude: showInAroundMe ? longitude : undefined,
      });
      setGroup(updated);
      setMessage('Group settings saved.');
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not save group.');
    } finally {
      setLoading(false);
    }
  }

  if (!group && !error) return null;

  return (
    <ScreenContainer>
      <ScrollView
        style={{ flex: 1, backgroundColor: theme.colors.background }}
        contentContainerStyle={[styles.content, { paddingBottom: 40 + insets.bottom }]}>
        <Pressable onPress={() => navigation.goBack()} style={styles.back}>
          <Ionicons name="chevron-back" size={22} color={theme.colors.primaryText} />
          <Text style={{ color: theme.colors.primaryText, fontFamily: theme.typography.sans }}>Back</Text>
        </Pressable>

        <Text style={[styles.title, { color: theme.colors.cardForeground, fontFamily: theme.typography.serif }]}>
          Group settings
        </Text>

        <TextInput
          value={name}
          onChangeText={setName}
          placeholder="Group name"
          placeholderTextColor={theme.colors.mutedForeground}
          style={[styles.input, { color: theme.colors.cardForeground, borderColor: theme.colors.border }]}
        />
        <TextInput
          value={description}
          onChangeText={setDescription}
          placeholder="Description"
          multiline
          placeholderTextColor={theme.colors.mutedForeground}
          style={[styles.input, styles.multiline, { color: theme.colors.cardForeground, borderColor: theme.colors.border }]}
        />

        <SettingsToggleRow
          icon="globe-outline"
          label="Public group"
          value={isPublic}
          onValueChange={setIsPublic}
        />

        <SettingsToggleRow
          icon="location-outline"
          label="Show in Around Me recommendations"
          value={showInAroundMe}
          onValueChange={handleAroundMeToggle}
        />

        {showInAroundMe ? (
          <AddressAutocompleteField
            value={address}
            placeId={placeId}
            placeholder="Street address"
            onChangeText={(next) => {
              setAddress(next);
              setPlaceId(null);
            }}
            onSelect={(place) => {
              setAddress(place.formattedAddress);
              setPlaceId(place.placeId);
              setCity(place.city);
              setRegion(place.state);
              setLatitude(place.latitude);
              setLongitude(place.longitude);
            }}
          />
        ) : null}

        {group?.pendingRequests && group.pendingRequests.length > 0 ? (
          <View style={{ gap: 8, marginBottom: 16 }}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans, fontSize: 16 }}>
              Join requests
            </Text>
            {group.pendingRequests.map((request: GroupJoinRequest) => (
              <View key={request.id} style={{ gap: 8, marginBottom: 8 }}>
                <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
                  {request.user?.displayName ?? 'Gocha user'}
                </Text>
                <CtaButton
                  label="Approve"
                  loading={joinBusyId === request.id}
                  onPress={() => void decideJoin(request.id, 'approve')}
                />
                <CtaButton
                  label="Decline"
                  disabled={joinBusyId === request.id}
                  onPress={() => void decideJoin(request.id, 'decline')}
                />
              </View>
            ))}
          </View>
        ) : null}

        {error ? <Text style={{ color: theme.colors.destructive }}>{error}</Text> : null}
        {message ? <Text style={{ color: theme.colors.primaryText, marginBottom: 8 }}>{message}</Text> : null}
        <CtaButton label="Save settings" loading={loading} onPress={save} />
      </ScrollView>
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  content: { padding: 16, paddingBottom: 40 },
  back: { flexDirection: 'row', alignItems: 'center', gap: 4, marginBottom: 12 },
  title: { fontSize: 28, marginBottom: 16 },
  input: {
    borderWidth: 1,
    borderRadius: 12,
    paddingHorizontal: 14,
    paddingVertical: 12,
    marginBottom: 12,
  },
  multiline: { minHeight: 90, textAlignVertical: 'top' },
});
