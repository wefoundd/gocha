import { useCallback, useRef, useState } from 'react';
import { Image, StyleSheet, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { formatApiError } from '../../api/formatApiError';
import { deleteStatus, fetchUserStatuses, type StatusItemRecord } from '../../api/client';
import { ConfirmDialog, LoadingShell, SettingsGroup, SettingsPage } from '../../components/app';
import { Banner, Button, EmptyState, IconButton, ListRow } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { openStatusComposer } from '../../navigation/rootNavigation';
import type { SettingsStackParamList } from '../../navigation/types';
import { statusExpiresLabel } from '../../status/statusLogic';
import { useGochaTheme } from '../../theme';

export function StatusSettingsScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user } = useAuth();
  const [items, setItems] = useState<StatusItemRecord[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [deleteId, setDeleteId] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const loadedForUser = useRef<number | null>(null);

  const load = useCallback(() => {
    if (!user?.id) {
      loadedForUser.current = null;
      setItems([]);
      return;
    }
    if (loadedForUser.current !== user.id) {
      loadedForUser.current = user.id;
      setItems(null);
    }
    setError(null);
    fetchUserStatuses(user.id)
      .then((payload) => setItems(payload.items))
      .catch((err) => {
        setError(formatApiError(err, t('status.loadFailed')));
        setItems([]);
      });
  }, [t, user?.id]);

  useFocusEffect(
    useCallback(() => {
      load();
    }, [load]),
  );

  async function confirmDelete() {
    if (deleteId == null) {
      return;
    }
    setBusy(true);
    try {
      await deleteStatus(deleteId);
      setItems((prev) => (prev ?? []).filter((item) => item.id !== deleteId));
      setDeleteId(null);
    } catch (err) {
      setError(formatApiError(err, t('status.deleteFailed')));
    } finally {
      setBusy(false);
    }
  }

  if (items === null && !error) {
    return <LoadingShell label={t('status.myStatus')} />;
  }

  const { colors, sizes, spacing, radii } = theme;
  const list = items ?? [];
  const thumbBox = { width: sizes.touch, height: sizes.touch, borderRadius: radii.control };

  return (
    <SettingsPage
      title={t('status.myStatus')}
      intro={t('status.manageHint')}
      onBack={() => navigation.goBack()}>
      {error ? (
        <View style={{ marginBottom: spacing.lg }}>
          <Banner tone="error" message={error} />
        </View>
      ) : null}

      {list.length === 0 ? (
        <EmptyState icon="ellipse-outline" title={t('status.empty')} />
      ) : (
        <SettingsGroup>
          {list.map((item, index) => {
            const title =
              item.text?.trim() ||
              (item.type === 'image'
                ? t('status.photo')
                : item.type === 'video'
                  ? t('status.video')
                  : t('status.text'));
            return (
              <ListRow
                key={item.id}
                title={title}
                subtitle={statusExpiresLabel(item.expiresAt, Date.now(), t)}
                numberOfLines={2}
                divider={index < list.length - 1}
                accessibilityHint={t('status.edit')}
                onPress={() => openStatusComposer({ itemId: item.id, afterSave: 'back' })}
                left={
                  item.type === 'image' && item.mediaUrl ? (
                    <Image source={{ uri: item.mediaUrl }} style={thumbBox} />
                  ) : (
                    <View
                      style={[
                        thumbBox,
                        styles.center,
                        {
                          backgroundColor:
                            item.type === 'text' ? item.backgroundColor : colors.media,
                        },
                      ]}>
                      <Ionicons
                        name={item.type === 'video' ? 'videocam' : 'text'}
                        size={sizes.icon}
                        color={colors.onMedia}
                      />
                    </View>
                  )
                }
                right={
                  <IconButton
                    icon="trash-outline"
                    variant="ghost"
                    accessibilityLabel={t('status.delete')}
                    onPress={() => setDeleteId(item.id)}
                  />
                }
              />
            );
          })}
        </SettingsGroup>
      )}

      <Button
        label={t('status.add')}
        icon="add"
        fullWidth
        onPress={() => openStatusComposer({ afterSave: 'back' })}
      />

      <ConfirmDialog
        visible={deleteId !== null}
        title={t('status.confirmDeleteTitle')}
        message={t('status.confirmDeleteBody')}
        confirmLabel={t('status.delete')}
        destructive
        onConfirm={() => {
          if (!busy) {
            void confirmDelete();
          }
        }}
        onCancel={() => setDeleteId(null)}
      />
    </SettingsPage>
  );
}

const styles = StyleSheet.create({
  center: { alignItems: 'center', justifyContent: 'center' },
});
