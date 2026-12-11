import { useState } from 'react';
import { Image, StyleSheet, Text, View } from 'react-native';

import { Button, DateTimeField, Sheet, Stepper, TextField } from '../ui';
import { ApiError } from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import { useLanguage } from '../../i18n/LanguageContext';
import { AddressAutocompleteField } from '../places/AddressAutocompleteField';
import { isSelectedPlace } from '../../places/addressPlaces';
import { MEDIA_PICKING_SUPPORTED, pickImage, type PickedMedia } from '../../chat/pickMedia';
import { SettingsToggleRow } from '../app';
import { useGochaTheme } from '../../theme';
import {
  RIDE_MAX_SEATS,
  RIDE_MIN_SEATS,
  RIDE_PLACE_MAX,
  clampSeats,
  emptyRideDraft,
  hasRideErrors,
  localIsoDate,
  rideRequest,
  rideServerErrors,
  validateRideDraft,
  type RideDraft,
  type RideField,
} from '../../chat/rideDraft';

export type GroupPostKind = 'offer' | 'poll' | 'rsvp' | 'ride';

export type GroupPostDraft = {
  type: GroupPostKind;
  title?: string;
  description?: string;
  location?: string;
  question?: string;
  kind?: 'vote' | 'multi';
  options?: string[];
  when?: string;
  where?: string;
  image?: PickedMedia;
  /** Ride fields, trimmed (`rideRequest`): places, `YYYY-MM-DD`, `HH:mm`, seats 1 to 8. */
  origin?: string;
  destination?: string;
  date?: string;
  time?: string;
  seats?: number;
};

type Props = {
  kind: GroupPostKind | null;
  onClose: () => void;
  onSubmit: (draft: GroupPostDraft) => Promise<void>;
};

function errorText(err: unknown, fallback: string): string {
  if (err instanceof ApiError) return formatApiError(err, fallback);
  return err instanceof Error && err.message ? err.message : fallback;
}

export function GroupPostComposer({ kind, onClose, onSubmit }: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing, radii } = theme;
  const { t } = useLanguage();
  const [title, setTitle] = useState('');
  const [description, setDescription] = useState('');
  const [location, setLocation] = useState('');
  const [locationPlaceId, setLocationPlaceId] = useState<string | null>(null);
  const [question, setQuestion] = useState('');
  const [optionA, setOptionA] = useState('');
  const [optionB, setOptionB] = useState('');
  const [optionC, setOptionC] = useState('');
  const [multi, setMulti] = useState(false);
  const [when, setWhen] = useState('');
  const [where, setWhere] = useState('');
  const [wherePlaceId, setWherePlaceId] = useState<string | null>(null);
  const [image, setImage] = useState<PickedMedia | null>(null);
  const [ride, setRide] = useState<RideDraft>(emptyRideDraft);
  const [rideErrors, setRideErrors] = useState<Partial<Record<RideField, string>>>({});
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const heading =
    kind === 'offer'
      ? t('chat.post.offer')
      : kind === 'poll'
        ? t('chat.post.poll')
        : kind === 'rsvp'
          ? t('chat.post.rsvp')
          : kind === 'ride'
            ? t('chat.post.ride')
            : '';

  const editRide = <K extends RideField>(field: K, value: RideDraft[K]) => {
    setRide((current) => ({ ...current, [field]: value }));
    setRideErrors((current) => {
      if (!current[field]) return current;
      const next = { ...current };
      delete next[field];
      return next;
    });
  };

  async function choosePhoto() {
    const picked = await pickImage();
    if (picked) {
      setImage(picked);
    }
  }

  async function submitRide() {
    setError(null);
    const found = validateRideDraft(ride);
    if (hasRideErrors(found)) {
      const translated: Partial<Record<RideField, string>> = {};
      for (const [field, key] of Object.entries(found)) {
        if (key) translated[field as RideField] = t(key);
      }
      setRideErrors(translated);
      return;
    }
    setRideErrors({});
    setLoading(true);
    try {
      await onSubmit(rideRequest(ride));
      setRide(emptyRideDraft());
      onClose();
    } catch (err) {
      // The server is the authority: its 422 words go on the fields they name.
      if (err instanceof ApiError && err.status === 422 && err.body.errors) {
        const { fields, other } = rideServerErrors(err.body.errors);
        setRideErrors(fields);
        setError(other ?? (Object.keys(fields).length > 0 ? null : err.message));
      } else {
        setError(errorText(err, t('chat.post.failed')));
      }
    } finally {
      setLoading(false);
    }
  }

  async function submit() {
    if (!kind) return;
    if (kind === 'ride') {
      await submitRide();
      return;
    }
    setError(null);
    if (kind === 'offer' && !title.trim()) {
      setError(t('chat.post.titleRequired'));
      return;
    }
    if (kind === 'poll' && !question.trim()) {
      setError(t('chat.post.questionRequired'));
      return;
    }
    if (kind === 'poll' && (!optionA.trim() || !optionB.trim())) {
      setError(t('chat.post.twoOptions'));
      return;
    }
    if (kind === 'rsvp' && !title.trim()) {
      setError(t('chat.post.titleRequired'));
      return;
    }
    if (kind === 'offer' && location.trim() && !isSelectedPlace(location, locationPlaceId)) {
      setError(t('chat.post.pickLocation'));
      return;
    }
    if (kind === 'rsvp' && where.trim() && !isSelectedPlace(where, wherePlaceId)) {
      setError(t('chat.post.pickWhere'));
      return;
    }
    setLoading(true);
    try {
      await onSubmit({
        type: kind,
        title: title.trim(),
        description: description.trim(),
        location: location.trim(),
        question: question.trim(),
        kind: multi ? 'multi' : 'vote',
        options: [optionA, optionB, optionC].map((item) => item.trim()).filter(Boolean),
        when: when.trim(),
        where: where.trim(),
        image: image ?? undefined,
      });
      onClose();
    } catch (err) {
      setError(errorText(err, t('chat.post.failed')));
    } finally {
      setLoading(false);
    }
  }

  const gap = { marginBottom: spacing.md };

  return (
    <Sheet
      visible={kind !== null}
      onClose={onClose}
      closeLabel={t('common.close')}
      title={heading}
      footer={
        <Button label={t('chat.post.submit')} loading={loading} fullWidth onPress={() => void submit()} />
      }>
      {kind === 'offer' ? (
        <>
          <TextField
            value={title}
            onChangeText={setTitle}
            placeholder={t('chat.post.fieldTitle')}
            accessibilityLabel={t('chat.post.fieldTitle')}
            style={gap}
          />
          <TextField
            value={description}
            onChangeText={setDescription}
            placeholder={t('chat.post.fieldDescription')}
            accessibilityLabel={t('chat.post.fieldDescription')}
            style={gap}
          />
          <View style={gap}>
            <AddressAutocompleteField
              value={location}
              placeId={locationPlaceId}
              types="geocode"
              placeholder={t('chat.post.fieldLocation')}
              onChangeText={(next) => {
                setLocation(next);
                setLocationPlaceId(null);
              }}
              onSelect={(place) => {
                setLocation(place.formattedAddress);
                setLocationPlaceId(place.placeId);
              }}
            />
          </View>
          {MEDIA_PICKING_SUPPORTED ? (
            <View style={gap}>
              <Button
                variant="secondary"
                icon="image-outline"
                label={image ? image.fileName : t('chat.post.addPhoto')}
                onPress={() => void choosePhoto()}
              />
            </View>
          ) : null}
          {image ? (
            <Image
              source={{ uri: image.uri }}
              style={[styles.preview, gap, { borderRadius: radii.card, backgroundColor: colors.surfaceAlt }]}
              resizeMode="cover"
            />
          ) : null}
        </>
      ) : null}

      {kind === 'poll' ? (
        <>
          <TextField
            value={question}
            onChangeText={setQuestion}
            placeholder={t('chat.post.fieldQuestion')}
            accessibilityLabel={t('chat.post.fieldQuestion')}
            style={gap}
          />
          <TextField
            value={optionA}
            onChangeText={setOptionA}
            placeholder={t('chat.post.option1')}
            accessibilityLabel={t('chat.post.option1')}
            style={gap}
          />
          <TextField
            value={optionB}
            onChangeText={setOptionB}
            placeholder={t('chat.post.option2')}
            accessibilityLabel={t('chat.post.option2')}
            style={gap}
          />
          <TextField
            value={optionC}
            onChangeText={setOptionC}
            placeholder={t('chat.post.option3')}
            accessibilityLabel={t('chat.post.option3')}
            style={gap}
          />
          <SettingsToggleRow
            icon="checkbox-outline"
            label={t('chat.post.multiple')}
            value={multi}
            onValueChange={setMulti}
          />
        </>
      ) : null}

      {kind === 'rsvp' ? (
        <>
          <TextField
            value={title}
            onChangeText={setTitle}
            placeholder={t('chat.post.fieldTitle')}
            accessibilityLabel={t('chat.post.fieldTitle')}
            style={gap}
          />
          <TextField
            value={when}
            onChangeText={setWhen}
            placeholder={t('chat.post.fieldWhen')}
            accessibilityLabel={t('chat.post.fieldWhen')}
            style={gap}
          />
          <View style={gap}>
            <AddressAutocompleteField
              value={where}
              placeId={wherePlaceId}
              types="geocode"
              placeholder={t('chat.post.fieldWhere')}
              onChangeText={(next) => {
                setWhere(next);
                setWherePlaceId(null);
              }}
              onSelect={(place) => {
                setWhere(place.formattedAddress);
                setWherePlaceId(place.placeId);
              }}
            />
          </View>
        </>
      ) : null}

      {kind === 'ride' ? (
        <>
          <TextField
            label={t('chat.ride.origin')}
            value={ride.origin}
            onChangeText={(next) => editRide('origin', next)}
            placeholder={t('chat.ride.originPlaceholder')}
            icon="location-outline"
            maxLength={RIDE_PLACE_MAX}
            error={rideErrors.origin}
            style={gap}
          />
          <TextField
            label={t('chat.ride.destination')}
            value={ride.destination}
            onChangeText={(next) => editRide('destination', next)}
            placeholder={t('chat.ride.destinationPlaceholder')}
            icon="flag-outline"
            maxLength={RIDE_PLACE_MAX}
            error={rideErrors.destination}
            style={gap}
          />
          <DateTimeField
            mode="date"
            label={t('chat.ride.date')}
            value={ride.date}
            onChange={(next) => editRide('date', next)}
            placeholder={t('chat.ride.datePlaceholder')}
            min={localIsoDate(new Date())}
            previousMonthLabel={t('chat.ride.previousMonth')}
            nextMonthLabel={t('chat.ride.nextMonth')}
            error={rideErrors.date}
            style={gap}
          />
          <DateTimeField
            mode="time"
            label={t('chat.ride.time')}
            value={ride.time}
            onChange={(next) => editRide('time', next)}
            placeholder={t('chat.ride.timePlaceholder')}
            hourLabel={t('chat.ride.hour')}
            minuteLabel={t('chat.ride.minute')}
            error={rideErrors.time}
            style={gap}
          />
          <Stepper
            label={t('chat.ride.seats')}
            value={ride.seats}
            min={RIDE_MIN_SEATS}
            max={RIDE_MAX_SEATS}
            onChange={(next) => editRide('seats', clampSeats(next))}
            decrementLabel={t('chat.ride.fewerSeats')}
            incrementLabel={t('chat.ride.moreSeats')}
            error={rideErrors.seats}
          />
          <Text
            style={[
              theme.text.caption,
              styles.start,
              { color: colors.textSecondary, fontFamily: theme.typography.sans, marginTop: spacing.xs },
              gap,
            ]}>
            {t('chat.ride.seatsHelp')}
          </Text>
        </>
      ) : null}

      {error ? (
        <Text
          accessibilityRole="alert"
          style={[theme.text.caption, styles.start, { color: colors.dangerText, fontFamily: theme.typography.sans, marginBottom: spacing.sm }]}>
          {error}
        </Text>
      ) : null}
    </Sheet>
  );
}

const styles = StyleSheet.create({
  preview: {
    width: '100%',
    height: 140,
  },
  start: {
    textAlign: 'auto',
  },
});
