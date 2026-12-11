import { useState } from 'react';
import { Linking, Platform, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useNavigation } from '@react-navigation/native';
import type { CompositeNavigationProp } from '@react-navigation/native';
import type { BottomTabNavigationProp } from '@react-navigation/bottom-tabs';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import {
  AiConsentUpdateSheet,
  ConfirmDialog,
  ProfileAvatar,
  SettingsGroup,
  SettingsPage,
} from '../../components/app';
import { Banner, ListRow, Switch } from '../../components/ui';
import { formatApiError } from '../../api/formatApiError';
import { LEGAL_URLS } from '../../config/api';
import type { RootTabParamList, SettingsStackParamList } from '../../navigation/types';
import { useAccounts } from '../../context/AccountsContext';
import { useAccountSettings } from '../../context/AccountSettingsContext';
import type { AccountSettingsPatch } from '../../api/client';
import {
  AI_CONSENT_ALWAYS_ON_VERSION,
  aiConsentUpdateAvailable,
  aiConsentWordingVersion,
} from '../../auth/aiConsent';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { languageLabel } from '../../i18n/languages';
import { useGochaTheme } from '../../theme';

type SettingsNavigationProp = CompositeNavigationProp<
  NativeStackNavigationProp<SettingsStackParamList, 'SettingsHome'>,
  BottomTabNavigationProp<RootTabParamList>
>;

export function SettingsScreen() {
  const navigation = useNavigation<SettingsNavigationProp>();
  const { theme, mode, setMode } = useGochaTheme();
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
  const [aiUpdateOpen, setAiUpdateOpen] = useState(false);
  // Draft wording that needs lawyer review; only when the server asks for version 2 (4-02).
  const aiAlwaysOnWording = aiConsentWordingVersion(user) >= AI_CONSENT_ALWAYS_ON_VERSION;
  const aiUpdateAvailable = aiConsentUpdateAvailable(user);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  async function handleAiToggle(enabled: boolean) {
    setAiSaving(true);
    setAiError(null);
    try {
      await setAiFeaturesEnabled(enabled);
    } catch (err) {
      setAiError(formatApiError(err, t('settings.aiFailed')));
    } finally {
      setAiSaving(false);
    }
  }

  async function handleSettingChange(patch: AccountSettingsPatch) {
    setSettingsError(null);
    try {
      await updateSettings(patch);
    } catch (err) {
      setSettingsError(formatApiError(err, t('settings.saveFailed')));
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
      setDeleteError(formatApiError(err, t('settings.deleteFailed')));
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

  const name = user?.chatDisplayName ?? user?.displayName ?? t('settings.defaultUser');
  const profileLines = [
    user?.email ?? user?.phone ?? '',
    user?.effectiveVerificationStatus === 'verified' ? t('settings.verified') : '',
    user?.status ?? '',
  ].filter(Boolean);
  const toggle = (label: string, value: boolean, onChange: (next: boolean) => void) => (
    <Switch value={value} onValueChange={onChange} accessibilityLabel={label} />
  );

  return (
    <SettingsPage title={t('settings.title')}>
      <SettingsGroup>
        <ListRow
          title={name}
          subtitle={profileLines.join('\n')}
          left={
            <ProfileAvatar
              avatarUrl={user?.avatarUrl}
              displayName={user?.chatDisplayName ?? user?.displayName}
              email={user?.email}
              userId={user?.id}
              size={theme.sizes.avatarLg}
            />
          }
          chevron
          divider={false}
          accessibilityHint={t('settings.editProfile')}
          onPress={() => navigation.navigate('ProfileSettings')}
        />
      </SettingsGroup>

      <SettingsGroup title={t('settings.account')}>
        <ListRow
          icon="people-outline"
          title={t('settings.accounts')}
          chevron
          onPress={() => navigation.navigate('Accounts')}
        />
        <ListRow
          icon="briefcase-outline"
          title={t('settings.chatProfile')}
          value={t(user?.profileMode === 'business' ? 'profileMode.business' : 'profileMode.personal')}
          chevron
          onPress={() => navigation.navigate('ProfileMode')}
        />
        <ListRow
          icon="at-outline"
          title={t('settings.username')}
          value={user?.username ? `@${user.username}` : undefined}
          chevron
          onPress={() => navigation.navigate('UsernameSettings')}
        />
        <ListRow
          icon="ellipse-outline"
          title={t('status.myStatus')}
          chevron
          onPress={() => navigation.navigate('StatusSettings')}
        />
        <ListRow
          icon="language-outline"
          title={t('settings.language')}
          value={languageLabel(user?.language)}
          chevron
          onPress={() => navigation.navigate('LanguageSettings')}
        />
        <ListRow
          icon="id-card-outline"
          title={t('settings.profileCards')}
          chevron
          onPress={() => navigation.navigate('ProfileCards')}
        />
        <ListRow
          icon="storefront-outline"
          title={t('settings.myListings')}
          chevron
          onPress={() => navigation.navigate('MyBusinessListings')}
        />
        {user?.profileMode === 'business' && user.activeBusinessListingId ? (
          <ListRow
            icon="pricetags-outline"
            title={t('catalog.settingsRow')}
            subtitle={
              user.businessChatName
                ? t('catalog.settingsRowHint').replace('{name}', user.businessChatName)
                : undefined
            }
            chevron
            onPress={() =>
              navigation.navigate('BusinessCatalog', { listingId: user.activeBusinessListingId as number })
            }
          />
        ) : null}
        {user?.profileMode === 'business' && user.activeBusinessListingId ? (
          <ListRow
            icon="receipt-outline"
            title={t('orders.title')}
            subtitle={
              user.businessChatName
                ? t('orders.settingsRowHint').replace('{name}', user.businessChatName)
                : undefined
            }
            chevron
            onPress={() =>
              navigation.navigate('BusinessOrders', { listingId: user.activeBusinessListingId as number })
            }
          />
        ) : null}
        <ListRow
          icon="bag-handle-outline"
          title={t('orders.historyTitle')}
          chevron
          onPress={() => navigation.navigate('OrderHistory')}
        />
        <ListRow
          icon="add-circle-outline"
          title={t('settings.listBusiness')}
          chevron
          divider={Boolean(user?.isAdmin)}
          onPress={() => navigation.navigate('BusinessListingForm')}
        />
        {user?.isAdmin ? (
          <ListRow
            icon="shield-outline"
            title={t('settings.adminReview')}
            chevron
            divider={false}
            onPress={() => navigation.navigate('AdminReview')}
          />
        ) : null}
      </SettingsGroup>

      <SettingsGroup title={t('settings.chats')}>
        <ListRow
          icon="pricetags-outline"
          title={t('settings.labelsGestures')}
          chevron
          onPress={() => navigation.navigate('ChatLabelsSettings')}
        />
        <ListRow
          icon="timer-outline"
          title={t('settings.disappearing')}
          chevron
          onPress={() => navigation.navigate('DisappearingMessagesSettings')}
        />
        <ListRow
          icon="eye-off-outline"
          title={t('settings.hiddenChats')}
          chevron
          onPress={() => navigation.navigate('HiddenChats')}
        />
        <ListRow
          icon="ban-outline"
          title={t('settings.blocked')}
          chevron
          onPress={() => navigation.navigate('BlockedChats')}
        />
        <ListRow
          icon="list-outline"
          title={t('settings.chatLists')}
          chevron
          divider={false}
          onPress={() => navigation.navigate('ChatListsSettings')}
        />
      </SettingsGroup>

      <SettingsGroup title={t('settings.privacy')} footer={t('settings.readReceiptsHint')}>
        <ListRow
          icon="checkmark-done-outline"
          title={t('settings.readReceipts')}
          divider={Platform.OS === 'web'}
          right={toggle(t('settings.readReceipts'), settings.privacy.readReceipts, (readReceipts) =>
            void handleSettingChange({ privacy: { readReceipts } }),
          )}
        />
        {/* No last-seen feature yet; kept off the store builds (guideline 2.1). */}
        {Platform.OS === 'web' ? (
          <ListRow
            icon="time-outline"
            title={t('settings.lastSeen')}
            divider={false}
            right={toggle(t('settings.lastSeen'), lastSeen, setLastSeen)}
          />
        ) : null}
      </SettingsGroup>

      {/* Saved to the account, but nothing sends pushes until 1A-08; kept off the
          store builds until then (guideline 2.1). */}
      {Platform.OS === 'web' ? (
        <SettingsGroup title={t('settings.notifications')}>
          <ListRow
            icon="notifications-outline"
            title={t('settings.push')}
            right={toggle(t('settings.push'), settings.notifications.messages, (messages) =>
              void handleSettingChange({ notifications: { messages } }),
            )}
          />
          <ListRow
            icon="chatbox-outline"
            title={t('settings.preview')}
            right={toggle(t('settings.preview'), settings.notifications.previews, (previews) =>
              void handleSettingChange({ notifications: { previews } }),
            )}
          />
          <ListRow
            icon="volume-medium-outline"
            title={t('settings.sound')}
            divider={false}
            right={toggle(t('settings.sound'), settings.notifications.sound, (sound) =>
              void handleSettingChange({ notifications: { sound } }),
            )}
          />
        </SettingsGroup>
      ) : null}
      {settingsError ? (
        <View style={{ marginBottom: theme.spacing.xl }}>
          <Banner tone="error" message={settingsError} />
        </View>
      ) : null}

      <SettingsGroup
        title={t('settings.ai')}
        footer={t(aiAlwaysOnWording && !aiUpdateAvailable ? 'aiConsent.settingsHintV2' : 'settings.aiHint')}>
        <ListRow
          icon="sparkles-outline"
          title={t('settings.aiFeatures')}
          divider={aiUpdateAvailable}
          right={toggle(t('settings.aiFeatures'), Boolean(user?.aiFeaturesEnabled), (enabled) => {
            if (!aiSaving) {
              void handleAiToggle(enabled);
            }
          })}
        />
        {aiUpdateAvailable ? (
          <ListRow
            icon="information-circle-outline"
            title={t('aiConsent.settings.reviewTitle')}
            subtitle={t('aiConsent.settings.reviewBody')}
            chevron
            divider={false}
            onPress={() => setAiUpdateOpen(true)}
          />
        ) : null}
      </SettingsGroup>
      <AiConsentUpdateSheet visible={aiUpdateOpen} onClose={() => setAiUpdateOpen(false)} />
      {aiError ? (
        <View style={{ marginBottom: theme.spacing.xl }}>
          <Banner tone="error" message={aiError} />
        </View>
      ) : null}

      {/* Roadmap note, not a feature; hidden on the store builds. */}
      {Platform.OS === 'web' ? (
        <SettingsGroup title={t('settings.collectiveTitle')}>
          <ListRow
            icon="ribbon-outline"
            title={t('settings.collectiveBody')}
            subtitle={t('settings.collectiveNote')}
            divider={false}
          />
        </SettingsGroup>
      ) : null}

      <SettingsGroup title={t('settings.appearance')}>
        <ListRow
          icon={mode === 'light' ? 'sunny-outline' : 'moon-outline'}
          title={t('settings.lightMode')}
          divider={false}
          right={toggle(t('settings.lightMode'), mode === 'light', (enabled) =>
            setMode(enabled ? 'light' : 'dark'),
          )}
        />
      </SettingsGroup>

      {__DEV__ ? (
        // Dev builds only; never in release navigation. Not translated on purpose.
        <SettingsGroup>
          <ListRow
            title="Component gallery (dev)"
            icon="color-palette-outline"
            chevron
            divider={false}
            onPress={() => navigation.navigate('ComponentGallery')}
          />
        </SettingsGroup>
      ) : null}

      <SettingsGroup title={t('settings.legal')}>
        <ListRow
          icon="document-text-outline"
          title={t('settings.privacyPolicy')}
          right={<ListRowGlyph name="open-outline" />}
          onPress={() => openLink(LEGAL_URLS.privacy)}
        />
        <ListRow
          icon="reader-outline"
          title={t('settings.terms')}
          right={<ListRowGlyph name="open-outline" />}
          onPress={() => openLink(LEGAL_URLS.terms)}
        />
        <ListRow
          icon="mail-outline"
          title={t('settings.contactSupport')}
          subtitle={LEGAL_URLS.supportEmail}
          divider={false}
          onPress={() => openLink(`mailto:${LEGAL_URLS.supportEmail}`)}
        />
      </SettingsGroup>

      <SettingsGroup>
        <ListRow
          icon="log-out-outline"
          title={accounts.length > 1 ? t('settings.signOutThis') : t('settings.signOut')}
          destructive
          onPress={() => void handleSignOut()}
        />
        <ListRow
          icon="trash-outline"
          title={deleting ? t('settings.deleting') : t('settings.deleteAccount')}
          destructive
          disabled={deleting}
          divider={false}
          onPress={() => setConfirmDelete(true)}
        />
      </SettingsGroup>
      {deleteError ? <Banner tone="error" message={deleteError} /> : null}

      <ConfirmDialog
        visible={confirmDelete}
        title={t('settings.deleteTitle')}
        message={t('settings.deleteBody')}
        confirmLabel={t('settings.deleteAccount')}
        destructive
        onConfirm={() => void handleDeleteAccount()}
        onCancel={() => setConfirmDelete(false)}
      />
    </SettingsPage>
  );
}

/** Trailing "opens outside the app" glyph for link rows. */
function ListRowGlyph({ name }: { name: 'open-outline' }) {
  const { theme } = useGochaTheme();
  return <Ionicons name={name} size={theme.sizes.icon} color={theme.colors.textSecondary} />;
}
