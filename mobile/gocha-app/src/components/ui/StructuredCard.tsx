import { useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Image, Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useLanguage } from '../../i18n/LanguageContext';
import { cardString } from '../../i18n/cardStrings';
import { useGochaTheme } from '../../theme';
import { Button } from './Button';
import {
  actionRequest,
  cardMode,
  choiceRequest,
  choiceShare,
  isolate,
  requestKey,
  resolveCardLabel,
  rowIcon,
  rowLine,
  type CardAction,
  type CardActRequest,
  type CardBadge,
  type StructuredCardData,
} from './structuredCardModel';

export type StructuredCardProps = {
  card: StructuredCardData;
  /**
   * Sends `act` (see `actionRequest` / `choiceRequest`). While the returned
   * promise is pending the pressed control shows a spinner and the others are
   * disabled; the new card then comes from the server (the answer and
   * `message.updated`). Nothing is changed optimistically.
   */
  onAct?: (request: CardActRequest) => Promise<unknown> | void;
  /** The card image failed to load (its signed link may have expired). */
  onMediaError?: (url: string) => void;
};

/**
 * The one structured card (plan 6.2, task 2-02). Draws only what the server
 * resolved in `message.card`; it holds no rules of its own. Contract and
 * slots: docs/design/structured-card.md
 */
export function StructuredCard({ card, onAct, onMediaError }: StructuredCardProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, radii, text } = theme;
  const { language, rtl } = useLanguage();
  const mode = cardMode(card);
  // The message list is forced LTR (bubble sides are physical), so the card
  // sets its own direction: in Arabic or Hebrew the icons, rows, choices and
  // footnote all start on the right, and every line starts on the same side
  // whatever script it holds (2-07; the footnote used to sit alone on the right).
  const dir = { direction: rtl ? 'rtl' : 'ltr' } as const;
  const line = { writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;
  // react-native-web reads start/end from `dir` (DirectionScope.web.tsx); native ignores it.
  const webDir = { dir: rtl ? 'rtl' : 'ltr' } as object;

  const say = useCallback(
    (labelKey: string | null, label: string, values: Record<string, string | number> = {}) =>
      resolveCardLabel(labelKey, label, values, (key) => cardString(language, key)),
    [language],
  );

  const [pending, setPending] = useState<string | null>(null);
  const mounted = useRef(true);
  useEffect(() => () => {
    mounted.current = false;
  }, []);

  const send = (request: CardActRequest) => {
    if (!onAct || pending) return;
    const key = requestKey(request);
    setPending(key);
    Promise.resolve(onAct(request))
      .catch(() => undefined)
      .finally(() => {
        if (mounted.current) setPending((current) => (current === key ? null : current));
      });
  };

  const press = (action: CardAction) => {
    if (action.enabled) send(actionRequest(action));
  };
  const busy = (action: CardAction) => pending === requestKey(actionRequest(action));

  const badge = (item: CardBadge | null) => {
    if (!item) return null;
    // Tinted fill with the tone colour as text: AA in light and dark (palette test).
    const tone = {
      neutral: { bg: colors.surfaceAlt, fg: colors.textSecondary },
      success: { bg: colors.successSoft, fg: colors.success },
      warning: { bg: colors.warningSoft, fg: colors.warning },
      danger: { bg: colors.dangerSoft, fg: colors.dangerText },
      info: { bg: colors.primarySoft, fg: colors.primaryText },
    }[item.tone];
    return (
      <View style={[styles.badge, { backgroundColor: tone.bg, borderRadius: radii.pill }]}>
        <Text style={[styles.badgeText, { color: tone.fg }]}>{say(item.labelKey, item.label).toUpperCase()}</Text>
      </View>
    );
  };

  const footnote = card.footnote ? (
    <Text style={[text.caption, line, { color: colors.textSecondary }]} numberOfLines={1}>
      {say(card.footnote.labelKey, card.footnote.label, card.footnote.params)}
    </Text>
  ) : null;

  const rows = card.rows.map((row, index) => (
    <View key={`${row.icon}-${index}`} style={[styles.row, { gap: spacing.xs }]}>
      <Ionicons name={rowIcon(row.icon)} size={16} color={colors.textSecondary} />
      <Text style={[text.caption, styles.flex, line, { color: colors.text }]} numberOfLines={1}>
        {rowLine(row.label !== null ? say(row.labelKey, row.label) : null, isolate(row.text))}
      </Text>
    </View>
  ));

  const frame = [
    styles.card,
    dir,
    { backgroundColor: colors.surface, borderColor: colors.border, borderRadius: radii.card, padding: spacing.md, gap: spacing.sm },
  ];

  if (mode === 'fallback') {
    return (
      <View {...webDir} style={frame}>
        <Text style={[text.label, line, { color: colors.text }]} numberOfLines={2}>{isolate(card.title)}</Text>
        {rows}
        <Text style={[text.caption, line, { color: colors.textSecondary }]}>
          {say('card.updateToRespond', 'Update Gocha to respond')}
        </Text>
      </View>
    );
  }

  if (mode === 'compact') {
    const action = card.secondaryAction ?? card.primaryAction;
    return (
      <View {...webDir} style={[frame, { paddingVertical: spacing.sm, gap: spacing.xs }]}>
        <View style={[styles.row, { gap: spacing.sm }]}>
          {card.media ? (
            <Image
              source={{ uri: card.media.url }}
              onError={() => card.media && onMediaError?.(card.media.url)}
              style={[styles.thumb, { borderRadius: radii.control }]}
            />
          ) : null}
          <Text style={[text.label, styles.flex, line, { color: colors.text }]} numberOfLines={1}>{isolate(card.title)}</Text>
          {badge(card.statusBadge)}
        </View>
        {footnote || action ? (
          <View style={[styles.row, { gap: spacing.sm }]}>
            <View style={styles.flex}>{footnote}</View>
            {action ? (
              <Button
                label={say(action.labelKey, action.label)}
                variant="ghost"
                size="small"
                loading={busy(action)}
                disabled={!action.enabled || pending !== null}
                onPress={() => press(action)}
              />
            ) : null}
          </View>
        ) : null}
      </View>
    );
  }

  return (
    <View {...webDir} style={frame}>
      {card.media ? (
        <Image
          source={{ uri: card.media.url }}
          onError={() => card.media && onMediaError?.(card.media.url)}
          style={[styles.hero, { borderRadius: radii.control, backgroundColor: colors.surfaceAlt }]}
          resizeMode="cover"
        />
      ) : null}
      <View style={[styles.row, styles.top, { gap: spacing.sm }]}>
        <Text style={[text.label, styles.flex, line, { color: colors.text }]}>{isolate(card.title)}</Text>
        {badge(card.statusBadge)}
      </View>
      {card.body ? (
        // An order's receipt lists every line (3-11); a post's description stays short.
        <Text style={[text.caption, line, { color: colors.textSecondary }]} numberOfLines={card.subject ? undefined : 3}>
          {isolate(card.body)}
        </Text>
      ) : null}
      {rows}
      {card.choices.map((choice) => {
        const label = choice.labelKey ? say(choice.labelKey, choice.label) : choice.label;
        const request = choiceRequest(choice);
        const choiceBusy = pending === requestKey(request);
        return (
          <Pressable
            key={choice.id}
            accessibilityRole={card.choiceMode === 'multi' ? 'checkbox' : 'radio'}
            accessibilityState={{ checked: choice.selected, disabled: !choice.enabled, busy: choiceBusy }}
            accessibilityLabel={`${label}, ${choice.count}`}
            disabled={!choice.enabled || pending !== null}
            onPress={() => send(request)}
            style={[
              styles.choice,
              {
                borderColor: choice.selected ? colors.primaryText : colors.border,
                borderRadius: radii.control,
                paddingHorizontal: spacing.md,
                gap: spacing.sm,
              },
            ]}>
            <View
              style={[
                styles.fill,
                {
                  width: `${Math.round(choiceShare(choice.count, card.choices) * 100)}%`,
                  // The label sits on the bar, so the fill must keep `text` readable (AA).
                  backgroundColor: choice.selected ? colors.primarySoft : colors.surfaceAlt,
                },
              ]}
            />
            <Text style={[text.caption, styles.flex, line, { color: colors.text }]} numberOfLines={2}>{isolate(label)}</Text>
            {choiceBusy ? (
              <ActivityIndicator size="small" color={colors.textSecondary} />
            ) : (
              <Text style={[text.caption, { color: colors.textSecondary }]}>{choice.count}</Text>
            )}
          </Pressable>
        );
      })}
      {footnote}
      {card.primaryAction ? (
        <Button
          label={say(card.primaryAction.labelKey, card.primaryAction.label)}
          variant={card.primaryAction.style === 'destructive' ? 'destructive' : 'primary'}
          size="small"
          fullWidth
          loading={busy(card.primaryAction)}
          disabled={!card.primaryAction.enabled || pending !== null}
          onPress={() => card.primaryAction && press(card.primaryAction)}
        />
      ) : null}
      {card.secondaryAction ? (
        <Button
          label={say(card.secondaryAction.labelKey, card.secondaryAction.label)}
          variant={card.secondaryAction.style === 'destructive' ? 'destructive' : 'secondary'}
          size="small"
          fullWidth
          loading={busy(card.secondaryAction)}
          disabled={!card.secondaryAction.enabled || pending !== null}
          onPress={() => card.secondaryAction && press(card.secondaryAction)}
        />
      ) : null}
      {card.extraActions.map((action) => (
        <Button
          key={`${action.id}:${action.choice ?? ''}`}
          label={say(action.labelKey, action.label)}
          variant={action.style === 'destructive' ? 'destructive' : 'secondary'}
          size="small"
          fullWidth
          loading={busy(action)}
          disabled={!action.enabled || pending !== null}
          onPress={() => press(action)}
        />
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  card: {
    width: 260,
    maxWidth: '100%',
    borderWidth: StyleSheet.hairlineWidth,
  },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  top: {
    alignItems: 'flex-start',
  },
  flex: {
    flex: 1,
    minWidth: 0,
  },
  hero: {
    width: '100%',
    height: 140,
  },
  thumb: {
    width: 36,
    height: 36,
  },
  badge: {
    paddingHorizontal: 8,
    paddingVertical: 2,
  },
  badgeText: {
    fontSize: 11,
    fontWeight: '700',
    letterSpacing: 0.4,
  },
  choice: {
    minHeight: 40,
    borderWidth: 1,
    flexDirection: 'row',
    alignItems: 'center',
    overflow: 'hidden',
  },
  fill: {
    position: 'absolute',
    start: 0,
    top: 0,
    bottom: 0,
    opacity: 0.16,
  },
});
