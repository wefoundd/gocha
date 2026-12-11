import { StyleSheet, View } from 'react-native';

import type { Weekday } from '../../business/aiDraftApi';
import { WEEKDAYS } from '../../business/aiDraftApi';
import type { HoursRow } from '../../business/aiDraftReview';
import { draftKey } from '../../business/catalogDraft';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import { Button, Chip, IconButton, TextField } from '../ui';

export const DAY_KEYS: Record<Weekday, StringKey> = {
  mon: 'aiSetup.day.mon',
  tue: 'aiSetup.day.tue',
  wed: 'aiSetup.day.wed',
  thu: 'aiSetup.day.thu',
  fri: 'aiSetup.day.fri',
  sat: 'aiSetup.day.sat',
  sun: 'aiSetup.day.sun',
};

type Props = {
  rows: HoursRow[];
  onChange: (rows: HoursRow[]) => void;
  disabled?: boolean;
};

/**
 * Opening hours as a list of periods (3-06): a day, an opening and a closing
 * time as HH:MM (closing may be 24:00 or past midnight). At most 21 periods,
 * 3 a day; the server checks the same rules (App\Support\OpeningHours).
 */
export function OpeningHoursEditor({ rows, onChange, disabled = false }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, radii } = theme;

  const patch = (key: string, next: Partial<HoursRow>) =>
    onChange(rows.map((row) => (row.key === key ? { ...row, ...next } : row)));

  function add() {
    const last = rows[rows.length - 1];
    const nextDay = last ? WEEKDAYS[(WEEKDAYS.indexOf(last.day) + 1) % WEEKDAYS.length] : 'mon';
    onChange([
      ...rows,
      { key: draftKey(), day: nextDay, opens: last?.opens ?? '09:00', closes: last?.closes ?? '17:00' },
    ]);
  }

  return (
    <View style={{ gap: spacing.sm }}>
      {rows.map((row) => (
        <View
          key={row.key}
          style={[styles.period, { gap: spacing.sm, padding: spacing.sm, borderRadius: radii.control, borderColor: colors.border }]}>
          <View style={[styles.days, { gap: spacing.xs }]}>
            {WEEKDAYS.map((day) => (
              <Chip
                key={day}
                label={t(DAY_KEYS[day])}
                selected={row.day === day}
                onPress={disabled ? undefined : () => patch(row.key, { day })}
              />
            ))}
          </View>
          <View style={[styles.times, { gap: spacing.sm }]}>
            <TextField
              style={styles.flex}
              label={t('aiSetup.hours.opens')}
              value={row.opens}
              onChangeText={(opens) => patch(row.key, { opens })}
              placeholder="09:00"
              keyboardType="numbers-and-punctuation"
              maxLength={5}
              disabled={disabled}
            />
            <TextField
              style={styles.flex}
              label={t('aiSetup.hours.closes')}
              value={row.closes}
              onChangeText={(closes) => patch(row.key, { closes })}
              placeholder="17:00"
              keyboardType="numbers-and-punctuation"
              maxLength={5}
              disabled={disabled}
            />
            <IconButton
              icon="trash-outline"
              variant="ghost"
              disabled={disabled}
              accessibilityLabel={t('aiSetup.hours.remove').replace('{day}', t(DAY_KEYS[row.day]))}
              style={{ marginTop: spacing.xl }}
              onPress={() => onChange(rows.filter((entry) => entry.key !== row.key))}
            />
          </View>
        </View>
      ))}
      {!disabled && rows.length < 21 ? (
        <Button label={t('aiSetup.hours.add')} variant="ghost" size="small" icon="add" onPress={add} />
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  period: { borderWidth: StyleSheet.hairlineWidth },
  days: { flexDirection: 'row', flexWrap: 'wrap' },
  times: { flexDirection: 'row', alignItems: 'flex-start' },
  flex: { flex: 1 },
});
