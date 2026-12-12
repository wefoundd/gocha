import { useEffect, useRef, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { ApiError } from '../../api/client';
import { fetchPublicCatalog, type PublicCatalogItem } from '../../business/catalogApi';
import { localIsoDate } from '../../chat/rideDraft';
import { requestReservation } from '../../commerce/commerceApi';
import { newIdempotencyKey } from '../../commerce/idempotency';
import { reservationStartsAt } from '../../commerce/reservationTime';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import { CatalogItemRow } from '../business/CatalogItemRow';
import { Banner, Button, DateTimeField, EmptyState, Sheet, SkeletonRow, Stepper, TextField } from '../ui';

export const PARTY_MIN = 1;
export const PARTY_MAX = 50;

type Props = {
  visible: boolean;
  onClose: () => void;
  businessId: number;
  businessName: string;
  resolveConversation: () => Promise<number>;
  onPlaced: (conversationId: number) => void;
  /** 4-09: a draft Gocha AI prepared; the sheet opens filled in and the person reviews and sends it. */
  initial?: { itemId: number; date: string; time: string; party: number; note: string };
};

function reservationErrorKey(error: unknown): StringKey {
  const code = error instanceof ApiError ? error.body.code : undefined;
  switch (code) {
    case 'SLOT_FULL':
      return 'reserve.error.slotFull';
    case 'INVALID_TIME':
      return 'reserve.error.past';
    case 'ITEM_UNAVAILABLE':
    case 'ITEM_NOT_BOOKABLE':
      return 'reserve.error.unavailable';
    case 'TOO_MANY_OPEN_RESERVATIONS':
      return 'reserve.error.tooMany';
    case 'BUSINESS_UNAVAILABLE':
    case 'FORBIDDEN':
      return 'order.error.businessUnavailable';
    case 'BUSINESS_CHAT_UNAVAILABLE':
      return 'order.error.chatClosed';
    case 'RATE_LIMITED':
      return 'order.error.rateLimited';
    default:
      return 'order.error.generic';
  }
}

/**
 * Booking a service (3-11): pick the service, a date and time, and the party
 * size. Sends the 3-10 reservation request with an idempotency key and the
 * business chat, which puts one reservation card there for the owner to
 * confirm or decline.
 */
export function ReservationSheet({ visible, onClose, businessId, businessName, resolveConversation, onPlaced, initial }: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing, radii, sizes } = theme;
  const { t, rtl } = useLanguage();
  const font = { fontFamily: theme.typography.sans };
  const line = { writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;

  const [services, setServices] = useState<PublicCatalogItem[] | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [itemId, setItemId] = useState<number | null>(null);
  const [date, setDate] = useState('');
  const [time, setTime] = useState('');
  const [party, setParty] = useState(2);
  const [note, setNote] = useState('');
  const [slotError, setSlotError] = useState<StringKey | null>(null);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<StringKey | null>(null);
  const keyRef = useRef<{ body: string; key: string } | null>(null);

  const load = () => {
    setLoadFailed(false);
    setServices(null);
    fetchPublicCatalog(businessId)
      .then((catalog) => {
        const list = catalog.items.filter((item) => item.type === 'service' && !item.soldOut);
        setServices(list);
        if (initial && list.some((item) => item.id === initial.itemId)) setItemId(initial.itemId);
        else if (list.length === 1) setItemId(list[0].id);
      })
      .catch(() => setLoadFailed(true));
  };

  useEffect(() => {
    if (!visible) return;
    if (initial) {
      setDate(initial.date);
      setTime(initial.time);
      setParty(Math.min(PARTY_MAX, Math.max(PARTY_MIN, initial.party)));
      setNote(initial.note);
      setSlotError(null);
    }
    load();
    setError(null);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [visible, businessId]);

  const submit = async () => {
    if (itemId === null) return;
    const slot = reservationStartsAt(date, time);
    if (!slot.ok) {
      setSlotError(slot.error === 'past' ? 'reserve.error.past' : 'reserve.error.pickTime');
      return;
    }
    setSending(true);
    setError(null);
    try {
      const conversationId = await resolveConversation();
      const body = {
        conversationId,
        itemId,
        startsAt: slot.startsAt,
        partySize: party,
        ...(note.trim() ? { note: note.trim() } : {}),
      };
      const signature = JSON.stringify([businessId, body]);
      if (keyRef.current?.body !== signature) {
        keyRef.current = { body: signature, key: newIdempotencyKey('res') };
      }
      await requestReservation(businessId, { idempotencyKey: keyRef.current.key, ...body });
      keyRef.current = null;
      setNote('');
      onPlaced(conversationId);
    } catch (caught) {
      setError(reservationErrorKey(caught));
    } finally {
      setSending(false);
    }
  };

  const content =
    services === null && !loadFailed ? (
      <View accessibilityLabel={t('common.loading')} accessibilityState={{ busy: true }}>
        <SkeletonRow />
        <SkeletonRow />
      </View>
    ) : loadFailed ? (
      <EmptyState icon="cloud-offline-outline" title={t('order.sheet.loadFailed')} actionLabel={t('common.tryAgain')} onAction={load} />
    ) : services && services.length === 0 ? (
      <EmptyState icon="calendar-outline" title={t('reserve.sheet.empty')} />
    ) : (
      <View style={{ gap: spacing.md }}>
        <Text style={[theme.text.label, font, line, { color: colors.text }]}>{t('reserve.sheet.service')}</Text>
        <View style={[styles.group, { borderColor: colors.border, borderRadius: radii.card }]}>
          {(services ?? []).map((item, index) => (
            <CatalogItemRow
              key={item.id}
              item={item}
              divider={index > 0}
              onPress={() => setItemId(item.id)}
              right={
                <Ionicons
                  name={itemId === item.id ? 'radio-button-on' : 'radio-button-off'}
                  size={sizes.icon}
                  color={itemId === item.id ? colors.primary : colors.textSecondary}
                  accessibilityElementsHidden
                  importantForAccessibility="no"
                />
              }
            />
          ))}
        </View>
        <DateTimeField
          mode="date"
          label={t('reserve.sheet.date')}
          value={date}
          onChange={(next) => {
            setDate(next);
            setSlotError(null);
          }}
          placeholder={t('chat.ride.datePlaceholder')}
          min={localIsoDate(new Date())}
          previousMonthLabel={t('chat.ride.previousMonth')}
          nextMonthLabel={t('chat.ride.nextMonth')}
        />
        <DateTimeField
          mode="time"
          label={t('reserve.sheet.time')}
          value={time}
          onChange={(next) => {
            setTime(next);
            setSlotError(null);
          }}
          placeholder={t('chat.ride.timePlaceholder')}
          hourLabel={t('chat.ride.hour')}
          minuteLabel={t('chat.ride.minute')}
          error={slotError ? t(slotError) : undefined}
        />
        <Stepper
          label={t('reserve.sheet.party')}
          value={party}
          min={PARTY_MIN}
          max={PARTY_MAX}
          onChange={setParty}
          decrementLabel={t('reserve.sheet.fewer')}
          incrementLabel={t('reserve.sheet.more')}
        />
        <TextField label={t('order.details.note')} value={note} onChangeText={setNote} maxLength={500} multiline />
        <Text style={[theme.text.caption, font, line, { color: colors.textSecondary }]}>{t('reserve.sheet.hint')}</Text>
        {error ? <Banner tone="error" message={t(error)} onDismiss={() => setError(null)} dismissLabel={t('common.close')} /> : null}
      </View>
    );

  return (
    <Sheet
      visible={visible}
      onClose={onClose}
      closeLabel={t('common.close')}
      title={t('reserve.sheet.title').replace('{name}', businessName)}
      testID="reservation-sheet"
      footer={
        services && services.length > 0 ? (
          <Button
            fullWidth
            label={t('reserve.sheet.request')}
            loading={sending}
            disabled={itemId === null}
            onPress={() => void submit()}
            testID="reservation-request"
          />
        ) : undefined
      }>
      {content}
    </Sheet>
  );
}

const styles = StyleSheet.create({
  group: { borderWidth: StyleSheet.hairlineWidth, overflow: 'hidden' },
});
