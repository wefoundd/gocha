import { useState } from 'react';
import { Pressable, StyleSheet, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';

import { SettingsGroup, SettingsPage } from '../../components/app';
import { Button, ListRow, Sheet, Switch, TextField } from '../../components/ui';
import { useChat } from '../../chat/ChatContext';
import type { StringKey } from '../../i18n/strings';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { LABEL_SWATCHES } from '../../theme/palette';

const LABEL_COLORS = LABEL_SWATCHES;
const SWATCH = 28;

const SWIPE_LABELS: Record<string, StringKey> = {
  pin: 'swipe.pin',
  read: 'swipe.read',
  archive: 'swipe.archive',
  mute: 'swipe.mute',
  delete: 'swipe.delete',
};

function LabelColorPicker({
  selected,
  onSelect,
}: {
  selected: string;
  onSelect: (color: string) => void;
}) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const slop = (theme.sizes.touch - SWATCH) / 2;

  return (
    <View
      accessibilityRole="radiogroup"
      accessibilityLabel={t('labels.colour')}
      style={[styles.colorRow, { gap: theme.spacing.lg, paddingVertical: theme.spacing.sm }]}>
      {LABEL_COLORS.map((color, index) => {
        const active = selected === color;
        return (
          <Pressable
            key={color}
            onPress={() => onSelect(color)}
            hitSlop={slop}
            accessibilityRole="radio"
            accessibilityState={{ selected: active }}
            accessibilityLabel={`${t('labels.colour')} ${index + 1}`}
            style={[
              styles.swatch,
              {
                backgroundColor: color,
                borderColor: active ? theme.colors.text : 'transparent',
              },
            ]}
          />
        );
      })}
    </View>
  );
}

export function ChatLabelsSettingsScreen() {
  const navigation = useNavigation();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const {
    labels,
    preferences,
    setLabelsEnabled,
    createLabel,
    updateLabel,
    deleteLabel,
    setSwipeRight,
    setSwipeLeft,
    setHiddenChatsPin,
    setChatLockPin,
  } = useChat();
  const [newName, setNewName] = useState('');
  const [newColor, setNewColor] = useState(LABEL_COLORS[0]);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [editName, setEditName] = useState('');
  const [editColor, setEditColor] = useState(LABEL_COLORS[0]);
  const [hiddenPin, setHiddenPin] = useState('');
  const [lockPin, setLockPin] = useState('');
  const [swipePicker, setSwipePicker] = useState<'right' | 'left' | null>(null);

  const swipeActions = ['pin', 'read', 'archive', 'mute', 'delete'] as const;
  const swipeLabel = (action: string) => (SWIPE_LABELS[action] ? t(SWIPE_LABELS[action]) : action);
  const pinState = (set: boolean) => t(set ? 'pins.set' : 'pins.notSet');
  const { spacing } = theme;
  const block = { gap: spacing.md, padding: spacing.lg };

  function startEditing(labelId: string) {
    const label = labels.find((item) => item.id === labelId);
    if (!label) return;
    setEditingId(labelId);
    setEditName(label.name);
    setEditColor(label.color);
  }

  function cancelEditing() {
    setEditingId(null);
    setEditName('');
    setEditColor(LABEL_COLORS[0]);
  }

  function saveEditing() {
    if (!editingId || !editName.trim()) return;
    updateLabel(editingId, { name: editName.trim(), color: editColor });
    cancelEditing();
  }

  const dot = (color: string) => (
    <View style={[styles.dot, { backgroundColor: color, borderRadius: theme.radii.pill }]} />
  );

  return (
    <SettingsPage title={t('labels.title')} onBack={() => navigation.goBack()} keyboard>
      <SettingsGroup>
        <ListRow
          icon="pricetag-outline"
          title={t('labels.enable')}
          divider={false}
          right={
            <Switch
              value={preferences.labelsEnabled}
              onValueChange={setLabelsEnabled}
              accessibilityLabel={t('labels.enable')}
            />
          }
        />
      </SettingsGroup>

      {preferences.labelsEnabled ? (
        <SettingsGroup title={t('labels.section')}>
          {labels.map((label) =>
            editingId === label.id ? (
              <View key={label.id} style={[block, styles.divider, { borderBottomColor: theme.colors.border }]}>
                <TextField
                  label={t('labels.name')}
                  value={editName}
                  onChangeText={setEditName}
                  placeholder={t('labels.name')}
                />
                <LabelColorPicker selected={editColor} onSelect={setEditColor} />
                <View style={[styles.actions, { gap: spacing.sm }]}>
                  <Button label={t('common.cancel')} variant="ghost" size="small" onPress={cancelEditing} />
                  <Button label={t('common.save')} size="small" onPress={saveEditing} />
                </View>
              </View>
            ) : (
              <ListRow
                key={label.id}
                title={label.name}
                left={dot(label.color)}
                right={
                  <View style={[styles.actions, { gap: spacing.xs }]}>
                    <Button
                      label={t('common.edit')}
                      variant="ghost"
                      size="small"
                      accessibilityLabel={`${t('common.edit')} ${label.name}`}
                      onPress={() => startEditing(label.id)}
                    />
                    <Button
                      label={t('common.delete')}
                      variant="ghost"
                      size="small"
                      accessibilityLabel={`${t('common.delete')} ${label.name}`}
                      onPress={() => deleteLabel(label.id)}
                    />
                  </View>
                }
              />
            ),
          )}
          <View style={block}>
            <TextField
              label={t('labels.new')}
              value={newName}
              onChangeText={setNewName}
              placeholder={t('labels.name')}
            />
            <LabelColorPicker selected={newColor} onSelect={setNewColor} />
            <Button
              label={t('labels.add')}
              icon="add"
              variant="secondary"
              fullWidth
              onPress={() => {
                if (!newName.trim()) return;
                createLabel(newName.trim(), newColor);
                setNewName('');
                setNewColor(LABEL_COLORS[(labels.length + 1) % LABEL_COLORS.length]);
              }}
            />
          </View>
        </SettingsGroup>
      ) : null}

      <SettingsGroup title={t('pins.section')}>
        <View style={[block, styles.divider, { borderBottomColor: theme.colors.border }]}>
          <TextField
            label={`${t('pins.hidden')} · ${pinState(Boolean(preferences.hiddenChatsPin))}`}
            value={hiddenPin}
            onChangeText={setHiddenPin}
            secureTextEntry
            keyboardType="number-pad"
            maxLength={6}
            placeholder={t('pins.newHidden')}
          />
          <Button
            label={t('pins.saveHidden')}
            variant="secondary"
            fullWidth
            onPress={() => {
              if (hiddenPin.length >= 4) {
                setHiddenChatsPin(hiddenPin);
                setHiddenPin('');
              }
            }}
          />
        </View>
        <View style={block}>
          <TextField
            label={`${t('pins.lock')} · ${pinState(Boolean(preferences.chatLockPin))}`}
            value={lockPin}
            onChangeText={setLockPin}
            secureTextEntry
            keyboardType="number-pad"
            maxLength={6}
            placeholder={t('pins.newLock')}
          />
          <Button
            label={t('pins.saveLock')}
            variant="secondary"
            fullWidth
            onPress={() => {
              if (lockPin.length >= 4) {
                setChatLockPin(lockPin);
                setLockPin('');
              }
            }}
          />
        </View>
      </SettingsGroup>

      <SettingsGroup title={t('swipe.section')}>
        <ListRow
          icon="arrow-forward-outline"
          title={t('swipe.right')}
          value={swipeLabel(preferences.swipeRight)}
          chevron
          onPress={() => setSwipePicker('right')}
        />
        <ListRow
          icon="arrow-back-outline"
          title={t('swipe.left')}
          value={swipeLabel(preferences.swipeLeft)}
          chevron
          divider={false}
          onPress={() => setSwipePicker('left')}
        />
      </SettingsGroup>

      <Sheet
        visible={swipePicker !== null}
        onClose={() => setSwipePicker(null)}
        closeLabel={t('common.cancel')}
        title={swipePicker === 'left' ? t('swipe.left') : t('swipe.right')}
        padded={false}>
        {swipeActions.map((action, index) => (
          <ListRow
            key={action}
            title={swipeLabel(action)}
            divider={index < swipeActions.length - 1}
            onPress={() => {
              if (swipePicker === 'right') {
                setSwipeRight(action);
              } else {
                setSwipeLeft(action);
              }
              setSwipePicker(null);
            }}
          />
        ))}
      </Sheet>
    </SettingsPage>
  );
}

const styles = StyleSheet.create({
  dot: { width: 12, height: 12 },
  colorRow: { flexDirection: 'row', flexWrap: 'wrap' },
  swatch: { width: SWATCH, height: SWATCH, borderRadius: SWATCH / 2, borderWidth: 2 },
  actions: { flexDirection: 'row', alignItems: 'center', justifyContent: 'flex-end' },
  divider: { borderBottomWidth: StyleSheet.hairlineWidth },
});
