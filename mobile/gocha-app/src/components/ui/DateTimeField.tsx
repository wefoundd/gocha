import { useState } from 'react';
import { Pressable, StyleSheet, Text, View, type StyleProp, type ViewStyle } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import {
  firstDayOfWeek,
  formatClock,
  formatHour,
  formatIsoDate,
  formatMonthYear,
  narrowWeekdays,
} from '../../utils/localeDateTime';
import { IconButton } from './IconButton';
import { useIsRtl } from './internal';

export type DateTimeFieldProps = {
  /** `date` keeps `YYYY-MM-DD`, `time` keeps `HH:mm` (24 h). */
  mode: 'date' | 'time';
  /** Shown above the field and read by screen readers. Pass `t(...)`. */
  label: string;
  /** The raw value, or '' when nothing is picked. */
  value: string;
  onChange: (value: string) => void;
  /** Shown while nothing is picked. */
  placeholder: string;
  /** Validation message; also turns the border red. */
  error?: string;
  /** Date mode: the first day that can be picked (`YYYY-MM-DD`). */
  min?: string;
  /** Spoken labels of the month arrows (date mode). */
  previousMonthLabel?: string;
  nextMonthLabel?: string;
  /** Spoken names of the two time columns (time mode). */
  hourLabel?: string;
  minuteLabel?: string;
  style?: StyleProp<ViewStyle>;
};

const MINUTE_STEP = 5;

function pad2(value: number): string {
  return value < 10 ? `0${value}` : String(value);
}

function iso(year: number, month: number, day: number): string {
  return `${year}-${pad2(month + 1)}-${pad2(day)}`;
}

/** Day numbers of a month grid, `null` for the blanks before day 1 and after the last day. */
function monthCells(year: number, month: number, weekStart: number): (number | null)[] {
  const lead = (new Date(year, month, 1).getDay() - weekStart + 7) % 7;
  const days = new Date(year, month + 1, 0).getDate();
  const cells: (number | null)[] = Array.from({ length: lead }, () => null);
  for (let day = 1; day <= days; day += 1) cells.push(day);
  while (cells.length % 7 !== 0) cells.push(null);
  return cells;
}

/**
 * Date or time field with an inline picker (task 2-07). Native has no date
 * picker module, so the picker is drawn here: a month grid for dates, hour
 * and minute grids for times, opened under the field inside the same sheet
 * (no second modal). Words come from the app language. The web twin
 * (`DateTimeField.web.tsx`) uses the browser's own date and time inputs.
 */
export function DateTimeField({
  mode,
  label,
  value,
  onChange,
  placeholder,
  error,
  min,
  previousMonthLabel = '',
  nextMonthLabel = '',
  hourLabel = '',
  minuteLabel = '',
  style,
}: DateTimeFieldProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const { language } = useLanguage();
  const rtl = useIsRtl();
  const font = { fontFamily: theme.typography.sans };
  const [open, setOpen] = useState(false);

  const today = new Date();
  const selected = mode === 'date' && /^\d{4}-\d{2}-\d{2}$/.test(value) ? value : '';
  const start = selected || min || iso(today.getFullYear(), today.getMonth(), today.getDate());
  const [view, setView] = useState(() => ({
    year: Number(start.slice(0, 4)),
    month: Number(start.slice(5, 7)) - 1,
  }));

  const shown = value ? (mode === 'date' ? formatIsoDate(value, language) : formatClock(value, language)) : '';
  const borderColor = error ? colors.dangerText : open ? colors.primaryText : colors.border;

  const cell = (selectedCell: boolean, disabled: boolean) => [
    styles.cell,
    {
      minHeight: sizes.touch,
      borderRadius: radii.control,
      backgroundColor: selectedCell ? colors.primary : 'transparent',
      opacity: disabled ? 0.35 : 1,
    },
  ];
  const cellText = (selectedCell: boolean) => [
    theme.text.caption,
    font,
    { color: selectedCell ? colors.onPrimary : colors.text },
  ];

  const datePicker = () => {
    const weekStart = firstDayOfWeek(language);
    const names = narrowWeekdays(language);
    const heads = Array.from({ length: 7 }, (_, index) => names[(weekStart + index) % 7]!);
    const cells = monthCells(view.year, view.month, weekStart);
    const minMonth = min ? min.slice(0, 7) : '';
    const thisMonth = `${view.year}-${pad2(view.month + 1)}`;
    const step = (delta: number) =>
      setView(({ year, month }) => {
        const next = new Date(year, month + delta, 1);
        return { year: next.getFullYear(), month: next.getMonth() };
      });
    const todayIso = iso(today.getFullYear(), today.getMonth(), today.getDate());
    return (
      <View style={{ gap: spacing.xs }}>
        <View style={styles.monthRow}>
          <IconButton
            icon={rtl ? 'chevron-forward' : 'chevron-back'}
            accessibilityLabel={previousMonthLabel}
            disabled={minMonth !== '' && thisMonth <= minMonth}
            onPress={() => step(-1)}
          />
          <Text
            accessibilityRole="header"
            style={[theme.text.label, font, styles.monthTitle, { color: colors.text }]}>
            {formatMonthYear(view.year, view.month, language)}
          </Text>
          <IconButton
            icon={rtl ? 'chevron-back' : 'chevron-forward'}
            accessibilityLabel={nextMonthLabel}
            onPress={() => step(1)}
          />
        </View>
        <View style={styles.grid}>
          {heads.map((name, index) => (
            <View key={`h${index}`} style={styles.cellBox} importantForAccessibility="no-hide-descendants">
              <Text style={[theme.text.small, font, styles.center, { color: colors.textSecondary }]}>{name}</Text>
            </View>
          ))}
          {cells.map((day, index) => {
            if (day === null) {
              return <View key={`b${index}`} style={styles.cellBox} />;
            }
            const dayIso = iso(view.year, view.month, day);
            const isSelected = dayIso === selected;
            const disabled = Boolean(min) && dayIso < (min as string);
            return (
              <View key={dayIso} style={styles.cellBox}>
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={formatIsoDate(dayIso, language)}
                  accessibilityState={{ selected: isSelected, disabled }}
                  disabled={disabled}
                  onPress={() => {
                    onChange(dayIso);
                    setOpen(false);
                  }}
                  style={[
                    ...cell(isSelected, disabled),
                    dayIso === todayIso && !isSelected
                      ? { borderWidth: 1, borderColor: colors.primaryText }
                      : null,
                  ]}>
                  <Text style={cellText(isSelected)}>{day}</Text>
                </Pressable>
              </View>
            );
          })}
        </View>
      </View>
    );
  };

  const timePicker = () => {
    const match = /^(\d{2}):(\d{2})$/.exec(value);
    const hour = match ? Number(match[1]) : null;
    const minute = match ? Number(match[2]) : null;
    const pick = (nextHour: number, nextMinute: number) => onChange(`${pad2(nextHour)}:${pad2(nextMinute)}`);
    const minutes = Array.from({ length: 60 / MINUTE_STEP }, (_, index) => index * MINUTE_STEP);
    return (
      <View style={{ gap: spacing.sm }}>
        <Text style={[theme.text.small, font, { color: colors.textSecondary }]}>{hourLabel}</Text>
        <View style={styles.grid} accessibilityLabel={hourLabel}>
          {Array.from({ length: 24 }, (_, h) => (
            <View key={`h${h}`} style={styles.cellBox6}>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel={formatClock(`${pad2(h)}:${pad2(minute ?? 0)}`, language)}
                accessibilityState={{ selected: hour === h }}
                onPress={() => pick(h, minute ?? 0)}
                style={cell(hour === h, false)}>
                <Text style={cellText(hour === h)} numberOfLines={1}>{formatHour(h, language)}</Text>
              </Pressable>
            </View>
          ))}
        </View>
        <Text style={[theme.text.small, font, { color: colors.textSecondary }]}>{minuteLabel}</Text>
        <View style={styles.grid} accessibilityLabel={minuteLabel}>
          {minutes.map((m) => (
            <View key={`m${m}`} style={styles.cellBox6}>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel={`${minuteLabel} ${pad2(m)}`}
                accessibilityState={{ selected: minute === m }}
                onPress={() => {
                  pick(hour ?? 9, m);
                  if (hour !== null) setOpen(false);
                }}
                style={cell(minute === m, false)}>
                <Text style={cellText(minute === m)}>{`:${pad2(m)}`}</Text>
              </Pressable>
            </View>
          ))}
        </View>
      </View>
    );
  };

  return (
    <View style={[{ gap: spacing.xs }, style]}>
      <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>{label}</Text>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={label}
        accessibilityValue={{ text: shown || placeholder }}
        accessibilityState={{ expanded: open }}
        accessibilityHint={error}
        onPress={() => setOpen((current) => !current)}
        style={[
          styles.box,
          {
            minHeight: sizes.touch,
            paddingHorizontal: spacing.md,
            gap: spacing.sm,
            borderRadius: radii.control,
            borderColor,
            backgroundColor: colors.surface,
          },
        ]}>
        <Ionicons
          name={mode === 'date' ? 'calendar-outline' : 'time-outline'}
          size={sizes.icon}
          color={colors.textSecondary}
        />
        <Text
          numberOfLines={1}
          style={[theme.text.body, font, styles.flex, { color: shown ? colors.text : colors.textSecondary }]}>
          {shown || placeholder}
        </Text>
        <Ionicons name={open ? 'chevron-up' : 'chevron-down'} size={sizes.icon - 4} color={colors.textSecondary} />
      </Pressable>
      {open ? (
        <View
          style={[
            styles.panel,
            { borderColor: colors.border, borderRadius: radii.control, padding: spacing.sm },
          ]}>
          {mode === 'date' ? datePicker() : timePicker()}
        </View>
      ) : null}
      {error ? (
        <Text accessibilityLiveRegion="polite" style={[theme.text.caption, font, { color: colors.dangerText }]}>
          {error}
        </Text>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  box: {
    flexDirection: 'row',
    alignItems: 'center',
    borderWidth: 1,
  },
  flex: {
    flex: 1,
    minWidth: 0,
  },
  panel: {
    borderWidth: StyleSheet.hairlineWidth,
  },
  monthRow: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  monthTitle: {
    flex: 1,
    textAlign: 'center',
  },
  grid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
  },
  cellBox: {
    width: `${100 / 7}%`,
    padding: 2,
  },
  cellBox6: {
    width: `${100 / 6}%`,
    padding: 2,
  },
  cell: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  center: {
    textAlign: 'center',
  },
});
