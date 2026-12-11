import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { fetchPlaceDetails, fetchPlacePredictions } from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import {
  isSelectedPlace,
  newPlacesSessionToken,
  type PlacePrediction,
  type SelectedPlace,
} from '../../places/addressPlaces';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { ListRow, TextField } from '../ui';

type Props = {
  value: string;
  placeId: string | null;
  onChangeText: (value: string) => void;
  onSelect: (place: SelectedPlace) => void;
  placeholder?: string;
  types?: 'address' | 'geocode';
  editable?: boolean;
};

export function AddressAutocompleteField({
  value,
  placeId,
  onChangeText,
  onSelect,
  placeholder,
  types = 'address',
  editable = true,
}: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  // The lookup effect reads the current language without re-running on a switch.
  const tRef = useRef(t);
  tRef.current = t;
  const sessionToken = useRef(newPlacesSessionToken());
  const [predictions, setPredictions] = useState<PlacePrediction[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const selected = isSelectedPlace(value, placeId);

  useEffect(() => {
    const needle = value.trim();
    if (!editable || selected || needle.length < 2) {
      setPredictions([]);
      setLoading(false);
      return;
    }

    let cancelled = false;
    const timer = setTimeout(() => {
      setLoading(true);
      setError(null);
      void fetchPlacePredictions(needle, sessionToken.current, types)
        .then((rows) => {
          if (!cancelled) {
            setPredictions(rows);
          }
        })
        .catch((err) => {
          if (!cancelled) {
            setPredictions([]);
            setError(formatApiError(err, tRef.current('address.suggestionsFailed')));
          }
        })
        .finally(() => {
          if (!cancelled) {
            setLoading(false);
          }
        });
    }, 250);

    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [editable, selected, types, value]);

  async function choose(prediction: PlacePrediction) {
    setLoading(true);
    setError(null);
    try {
      const place = await fetchPlaceDetails(prediction.placeId, sessionToken.current);
      sessionToken.current = newPlacesSessionToken();
      setPredictions([]);
      onSelect(place);
    } catch (err) {
      setError(formatApiError(err, t('address.useFailed')));
    } finally {
      setLoading(false);
    }
  }

  const { colors, spacing, sizes, radii } = theme;
  const hint = [theme.text.caption, { color: colors.textSecondary, fontFamily: theme.typography.sans }];
  const fieldPlaceholder = placeholder ?? t('address.placeholder');

  return (
    <View style={{ marginBottom: spacing.md, gap: spacing.sm }}>
      <TextField
        value={value}
        onChangeText={(next) => {
          onChangeText(next);
        }}
        disabled={!editable}
        placeholder={fieldPlaceholder}
        accessibilityLabel={fieldPlaceholder}
        autoCorrect={false}
        autoCapitalize="none"
        icon="location-outline"
        right={
          selected ? (
            <Ionicons
              name="checkmark-circle"
              size={sizes.icon}
              color={colors.success}
              accessibilityLabel={t('address.selected')}
            />
          ) : null
        }
      />
      {value.trim() !== '' && !selected ? <Text style={hint}>{t('address.selectSuggested')}</Text> : null}
      {loading && predictions.length === 0 ? (
        <View style={[styles.row, { gap: spacing.sm }]}>
          <ActivityIndicator color={colors.primaryText} />
          <Text style={hint}>{t('address.searching')}</Text>
        </View>
      ) : null}
      {predictions.length > 0 ? (
        <View
          style={[
            styles.list,
            { borderColor: colors.border, borderRadius: radii.control, backgroundColor: colors.surface },
          ]}>
          {predictions.map((prediction, index) => (
            <ListRow
              key={prediction.placeId}
              icon="location-outline"
              title={prediction.mainText}
              subtitle={prediction.secondaryText || undefined}
              divider={index < predictions.length - 1}
              onPress={() => void choose(prediction)}
              accessibilityLabel={t('address.selectA11y').replace('{address}', prediction.description)}
            />
          ))}
        </View>
      ) : null}
      {value.trim().length >= 2 && !selected && !loading && predictions.length === 0 && !error ? (
        <Text style={hint}>{t('address.noMatches')}</Text>
      ) : null}
      {error ? (
        <Text
          accessibilityRole="alert"
          style={[theme.text.caption, { color: colors.dangerText, fontFamily: theme.typography.sans }]}>
          {error}
        </Text>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center' },
  list: { borderWidth: StyleSheet.hairlineWidth, overflow: 'hidden' },
});
