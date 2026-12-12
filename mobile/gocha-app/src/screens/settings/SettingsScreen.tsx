import { useState } from 'react';
import { Linking, Platform, Pressable, ScrollView, Text, View, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { ConfirmDialog, ProfileAvatar, SectionLabel, SettingsToggleRow } from '../../components/app';
import { formatApiError } from '../../api/formatApiError';
import { LEGAL_URLS } from '../../config/api';
import { useNavigation } from '@react-navigation/native';
import type { CompositeNavigationProp } from '@react-navigation/native';
import type { BottomTabNavigationProp } from '@react-navigation/bottom-tabs';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import type { RootTabParamList, SettingsStackParamList } from '../../navigation/types';
import { useAccounts } from '../../context/AccountsContext';
import { useAccountSettings } from '../../context/AccountSettingsContext';
import type { AccountSettingsPatch } from '../../api/client';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { languageLabel } from '../../i18n/languages';
import { useGochaTheme } from '../../theme';
import type { ThemePreference } from '../../theme/themeStore';
import type { StringKey } from '../../i18n/strings';
import { ScreenContainer } from '../../components/app/ScreenContainer';

type SettingsNavigationProp = CompositeNavigationProp<
  NativeStackNavigationProp<SettingsStackParamList, 'SettingsHome'>,
  BottomTabNavigationProp<RootTabParamList>
>;

const THEME_CHOICES: { value: ThemePreference; label: StringKey }[] = [
  { value: 'system', label: 'settings.theme.system' },
  { value: 'light', label: 'settings.theme.light' },
  { value: 'dark', label: 'settings.theme.dark' },
];

export function SettingsScreen() {
  const navigation = useNavigation<SettingsNavigationProp>();
  const { theme, preference, setPreference } = useGochaTheme();
  const { accounts } = useAccounts();
  const { user, signOut, deleteAccount, setAiFeaturesEnabled } = useAuth();
  const { t } = useLanguage();
  const { settings, updateSettings } = useAccountSettings();
  const [settingsError, setSettingsError] = useState<string | null>(null);
  // No last-seen feature exists yet (nothing shows when anyone was last online),
  // so this switch is not saved. It stays web-only until that feature is built.
  const [lastSeen, setLastSeen] = useState(true);
  const [aiSaving, setAiSaving] = useState(false);
  const [aiError, setAiError] = useState<string | null>(null);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  async function handleAiToggle(enabled: boolean) {
    setAiSaving(true);
    setAiError(null);
    try {
      await setAiFeaturesEnabled(enabled);
    } catch (err) {
      setAiError(formatApiError(err, 'Could not update AI features.'));
    } finally {
      setAiSaving(false);
    }
  }

  async function handleSettingChange(patch: AccountSettingsPatch) {
    setSettingsError(null);
    try {
      await updateSettings(patch);
    } catch (err) {
      setSettingsError(formatApiError(err, 'Could not save that setting. Please try again.'));
    }
  }

  async function handleDeleteAccount() {
    setConfirmDelete(false);
    setDeleting(true);
    setDeleteError(null);
    try {
      const result = await deleteAccount();
      if (result === 'switched') {
        navigation.navigate('ChatsTab', { screen: 'ChatsList' });
      }
    } catch (err) {
      setDeleteError(formatApiError(err, 'Could not delete your account. Please try again.'));
    } finally {
      setDeleting(false);
    }
  }

  function openLink(url: string) {
    Linking.openURL(url).catch(() => undefined);
  }

  async function handleSignOut() {
    const result = await signOut();
    if (result === 'switched') {
      navigation.navigate('ChatsTab', { screen: 'ChatsList' });
    }
  }

  return (
    <ScreenContainer>
      <ScrollView
        style={{ flex: 1, backgroundColor: theme.colors.background }}
        contentContainerStyle={styles.content}>
        <Text
          style={{
            color: theme.colors.cardForeground,
            fontFamily: theme.typography.serif,
            fontSize: 28,
            marginBottom: 12,
          }}>
          {t('settings.title')}
        </Text>

        <Pressable
          onPress={() => navigation.navigate('ProfileSettings')}
          accessibilityRole="button"
          style={({ pressed }) => [
            styles.profileCard,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
              opacity: pressed ? 0.92 : 1,
            },
            Platform.OS === 'web' ? ({ cursor: 'pointer' } as object) : null,
          ]}>
          <ProfileAvatar
            avatarUrl={user?.avatarUrl}
            displayName={user?.chatDisplayName ?? user?.displayName}
            email={user?.email}
            userId={user?.id}
            size={56}
            style={styles.profileAvatar}
          />
          <View style={{ flex: 1 }}>
            <Text
              style={{
                color: theme.colors.cardForeground,
                fontFamily: theme.typography.sans,
                fontSize: 18,
                fontWeight: '600',
              }}>
              {user?.chatDisplayName ?? user?.displayName ?? 'Gocha user'}
            </Text>
            <Text
              style={{
                color: theme.colors.mutedForeground,
                fontFamily: theme.typography.sans,
                fontSize: 14,
              }}>
              {user?.email ?? user?.phone ?? ''}
            </Text>
            {user?.effectiveVerificationStatus === 'verified' ? (
              <Text style={{ color: theme.colors.primary, fontFamily: theme.typography.sans, fontSize: 13, marginTop: 4 }}>
                {t('settings.verified')}
              </Text>
            ) : null}
            {user?.status ? (
              <Text
                style={{
                  color: theme.colors.mutedForeground,
                  fontFamily: theme.typography.sans,
                  fontSize: 14,
                  marginTop: 4,
                }}>
                {user.status}
              </Text>
            ) : null}
          </View>
          <Ionicons name="chevron-forward" size={20} color={theme.colors.mutedForeground} />
        </Pressable>

        <SectionLabel>{t('settings.account')}</SectionLabel>
        <View
          style={[
            styles.card,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
            },
          ]}>
          <Pressable onPress={() => navigation.navigate('Accounts')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              {t('settings.accounts')}
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => navigation.navigate('ProfileMode')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              {t('settings.chatProfile')} ({user?.profileMode ?? 'personal'})
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => navigation.navigate('UsernameSettings')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              {t('settings.username')} {user?.username ? `(@${user.username})` : ''}
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => navigation.navigate('StatusSettings')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              {t('status.myStatus')}
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => navigation.navigate('LanguageSettings')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              {t('settings.language')} ({languageLabel(user?.language)})
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => navigation.navigate('ProfileCards')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              {t('settings.profileCards')}
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => navigation.navigate('MyBusinessListings')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              {t('settings.myListings')}
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => navigation.navigate('BusinessListingForm')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              {t('settings.listBusiness')}
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          {user?.isAdmin ? (
            <>
              <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
              <Pressable onPress={() => navigation.navigate('AdminReview')} style={styles.linkRow}>
                <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
                  {t('settings.adminReview')}
                </Text>
                <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
              </Pressable>
            </>
          ) : null}
        </View>

        <SectionLabel>{t('settings.chats')}</SectionLabel>
        <View
          style={[
            styles.card,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
            },
          ]}>
          <Pressable
            onPress={() => navigation.navigate('ChatLabelsSettings')}
            style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              Labels, lists & swipe gestures
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable
            onPress={() => navigation.navigate('DisappearingMessagesSettings')}
            style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              Disappearing messages
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => navigation.navigate('HiddenChats')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              Hidden chats
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => navigation.navigate('BlockedChats')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              Blocked contacts
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => navigation.navigate('ChatListsSettings')} style={styles.linkRow}>
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              Manage chat lists
            </Text>
            <Ionicons name="chevron-forward" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
        </View>

        <SectionLabel>{t('settings.privacy')}</SectionLabel>
        <View
          style={[
            styles.card,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
            },
          ]}>
          <SettingsToggleRow
            icon="shield-checkmark-outline"
            label="Read receipts"
            value={settings.privacy.readReceipts}
            onValueChange={(readReceipts) => void handleSettingChange({ privacy: { readReceipts } })}
          />
          <Text
            style={{
              color: theme.colors.mutedForeground,
              fontFamily: theme.typography.sans,
              fontSize: 13,
              lineHeight: 18,
              paddingBottom: 12,
            }}>
            When off, people don't see when you've read their messages, and you don't see when they've read
            yours.
          </Text>
          {/* No last-seen feature yet; kept off the store builds (guideline 2.1). */}
          {Platform.OS === 'web' ? (
            <>
              <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
              <SettingsToggleRow
                icon="person-outline"
                label="Last seen"
                value={lastSeen}
                onValueChange={setLastSeen}
              />
            </>
          ) : null}
        </View>

        {/* Saved to the account, but nothing sends pushes until 1A-08; kept off the
            store builds until then (guideline 2.1). */}
        {Platform.OS === 'web' ? (
          <>
        <SectionLabel>{t('settings.notifications')}</SectionLabel>
        <View
          style={[
            styles.card,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
            },
          ]}>
          <SettingsToggleRow
            icon="notifications-outline"
            label="Push notifications"
            value={settings.notifications.messages}
            onValueChange={(messages) => void handleSettingChange({ notifications: { messages } })}
          />
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <SettingsToggleRow
            icon="chatbox-outline"
            label="Show message preview"
            value={settings.notifications.previews}
            onValueChange={(previews) => void handleSettingChange({ notifications: { previews } })}
          />
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <SettingsToggleRow
            icon="volume-medium-outline"
            label="Notification sound"
            value={settings.notifications.sound}
            onValueChange={(sound) => void handleSettingChange({ notifications: { sound } })}
          />
        </View>
          </>
        ) : null}
        {settingsError ? (
          <Text style={{ color: theme.colors.destructive, marginBottom: 16 }}>{settingsError}</Text>
        ) : null}

        <SectionLabel>{t('settings.ai')}</SectionLabel>
        <View
          style={[
            styles.card,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
            },
          ]}>
          <SettingsToggleRow
            icon="sparkles"
            label="AI features"
            value={Boolean(user?.aiFeaturesEnabled)}
            onValueChange={(enabled) => {
              if (!aiSaving) {
                void handleAiToggle(enabled);
              }
            }}
          />
          <Text
            style={{
              color: theme.colors.mutedForeground,
              fontFamily: theme.typography.sans,
              fontSize: 13,
              lineHeight: 18,
              paddingBottom: 12,
            }}>
            Translation, Catch Up summaries and Gocha AI send your message text to OpenAI. Off means
            nothing is sent.
          </Text>
          {aiError ? (
            <Text style={{ color: theme.colors.destructive, paddingBottom: 12 }}>{aiError}</Text>
          ) : null}
        </View>
        {/* Roadmap note, not a feature; hidden on the store builds. */}
        {Platform.OS === 'web' ? (
          <>
        <SectionLabel>GOCHA COLLECTIVE (BUILD 3)</SectionLabel>
        <View
          style={[
            styles.card,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
            },
          ]}>
          <Text
            style={{
              color: theme.colors.mutedForeground,
              fontFamily: theme.typography.sans,
              fontSize: 14,
              lineHeight: 20,
            }}>
            Collective membership, negotiated discounts, and app linkage ship in Build 3.
            Phase 2 may start as a standalone website first.
          </Text>
        </View>
          </>
        ) : null}

        <SectionLabel>{t('settings.appearance')}</SectionLabel>
        <View
          style={[
            styles.card,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
            },
          ]}>
          {/* System / Light / Dark (device test fixes; replaced the "Light mode" switch). */}
          {THEME_CHOICES.map((choice, index) => {
            const isSelected = preference === choice.value;
            return (
              <View key={choice.value}>
                {index > 0 ? <View style={[styles.divider, { backgroundColor: theme.colors.border }]} /> : null}
                <Pressable
                  onPress={() => setPreference(choice.value)}
                  style={styles.linkRow}
                  accessibilityRole="radio"
                  accessibilityState={{ selected: isSelected }}>
                  <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
                    {t(choice.label)}
                  </Text>
                  {isSelected ? <Ionicons name="checkmark" size={20} color={theme.colors.primary} /> : null}
                </Pressable>
              </View>
            );
          })}
        </View>

        <SectionLabel>LEGAL & SUPPORT</SectionLabel>
        <View
          style={[
            styles.card,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
            },
          ]}>
          <Pressable onPress={() => openLink(LEGAL_URLS.privacy)} style={styles.linkRow} accessibilityRole="link">
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              Privacy Policy
            </Text>
            <Ionicons name="open-outline" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable onPress={() => openLink(LEGAL_URLS.terms)} style={styles.linkRow} accessibilityRole="link">
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              Terms of Use
            </Text>
            <Ionicons name="open-outline" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
          <View style={[styles.divider, { backgroundColor: theme.colors.border }]} />
          <Pressable
            onPress={() => openLink(`mailto:${LEGAL_URLS.supportEmail}`)}
            style={styles.linkRow}
            accessibilityRole="link">
            <Text style={{ color: theme.colors.cardForeground, fontFamily: theme.typography.sans }}>
              Contact support ({LEGAL_URLS.supportEmail})
            </Text>
            <Ionicons name="mail-outline" size={18} color={theme.colors.mutedForeground} />
          </Pressable>
        </View>

        <Pressable
          onPress={handleSignOut}
          style={[
            styles.signOutCard,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
            },
          ]}>
          <Text
            style={{
              color: theme.colors.destructive,
              fontFamily: theme.typography.sans,
              fontSize: theme.typography.body,
              textAlign: 'center',
            }}>
            {accounts.length > 1 ? t('settings.signOutThis') : t('settings.signOut')}
          </Text>
        </Pressable>

        <Pressable
          onPress={() => setConfirmDelete(true)}
          disabled={deleting}
          accessibilityRole="button"
          style={[
            styles.signOutCard,
            {
              backgroundColor: theme.colors.card,
              borderColor: theme.colors.destructive,
              borderRadius: theme.radii.card,
              opacity: deleting ? 0.6 : 1,
            },
          ]}>
          <Text
            style={{
              color: theme.colors.destructive,
              fontFamily: theme.typography.sans,
              fontSize: theme.typography.body,
              textAlign: 'center',
            }}>
            {deleting ? 'Deleting account…' : 'Delete account'}
          </Text>
        </Pressable>
        {deleteError ? (
          <Text style={{ color: theme.colors.destructive, textAlign: 'center', marginTop: 8 }}>
            {deleteError}
          </Text>
        ) : null}

        <ConfirmDialog
          visible={confirmDelete}
          title="Delete your account?"
          message="This permanently deletes your account, profile, messages you sent, statuses, profile cards and business listings. This cannot be undone."
          confirmLabel="Delete account"
          destructive
          onConfirm={() => void handleDeleteAccount()}
          onCancel={() => setConfirmDelete(false)}
        />
      </ScrollView>
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  content: {
    padding: 16,
    paddingBottom: 32,
  },
  profileCard: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    padding: 14,
    borderWidth: 1,
    marginBottom: 16,
  },
  profileAvatar: {
    width: 56,
    height: 56,
  },
  card: {
    paddingHorizontal: 14,
    borderWidth: 1,
    marginBottom: 16,
  },
  divider: {
    height: StyleSheet.hairlineWidth,
  },
  signOutCard: {
    borderWidth: 1,
    marginTop: 8,
    paddingVertical: 14,
  },
  linkRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingVertical: 14,
  },
});
