import { useMemo, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { BUSINESS_INDUSTRY_IDS, BUSINESS_INDUSTRY_LABELS, industryLabel } from '../../data/businessIndustries';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { ListRow, Sheet, TextField } from '../ui';

type IndustryOption = { id: string; label: string };

type Props = {
  value: string;
  onChange: (id: string) => void;
  options?: IndustryOption[];
};

/** Field that opens a searchable sheet of industries. */
export function IndustryPicker({ value, onChange, options }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, sizes, radii } = theme;
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState('');

  const items = useMemo(() => {
    if (options?.length) {
      return options;
    }
    return BUSINESS_INDUSTRY_IDS.map((id) => ({ id, label: BUSINESS_INDUSTRY_LABELS[id] }));
  }, [options]);

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return items;
    return items.filter(
      (item) => item.label.toLowerCase().includes(q) || item.id.toLowerCase().includes(q),
    );
  }, [items, query]);

  function close() {
    setOpen(false);
  }

  return (
    <>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={`${t('businessForm.industry')}, ${value ? industryLabel(value) : ''}`}
        onPress={() => setOpen(true)}
        style={({ pressed }) => [
          styles.trigger,
          {
            minHeight: sizes.touch,
            paddingHorizontal: spacing.md,
            gap: spacing.sm,
            borderRadius: radii.control,
            borderColor: colors.border,
            backgroundColor: pressed ? colors.surfaceAlt : colors.surface,
          },
        ]}>
        <Text
          style={[
            theme.text.body,
            styles.flex,
            {
              color: value ? colors.text : colors.textSecondary,
              fontFamily: theme.typography.sans,
            },
          ]}>
          {value ? industryLabel(value) : t('businessForm.industry')}
        </Text>
        <Ionicons name="chevron-down" size={sizes.icon} color={colors.textSecondary} />
      </Pressable>

      <Sheet
        visible={open}
        onClose={close}
        closeLabel={t('common.close')}
        title={t('businessForm.industry')}
        padded={false}>
        <View style={{ paddingHorizontal: spacing.lg, paddingBottom: spacing.sm }}>
          <TextField
            icon="search-outline"
            value={query}
            onChangeText={setQuery}
            placeholder={t('businessForm.searchIndustries')}
            accessibilityLabel={t('businessForm.searchIndustries')}
            autoCapitalize="none"
            autoCorrect={false}
          />
        </View>
        {filtered.map((item) => {
          const active = item.id === value;
          return (
            <ListRow
              key={item.id}
              title={item.label}
              onPress={() => {
                onChange(item.id);
                setOpen(false);
                setQuery('');
              }}
              right={
                active ? (
                  <Ionicons name="checkmark" size={sizes.icon} color={colors.primaryText} />
                ) : undefined
              }
              accessibilityHint={active ? t('common.selected') : undefined}
            />
          );
        })}
      </Sheet>
    </>
  );
}

const styles = StyleSheet.create({
  trigger: {
    flexDirection: 'row',
    alignItems: 'center',
    borderWidth: 1,
  },
  flex: { flex: 1 },
});
