import { useState } from 'react';
import { Image, StyleSheet, Text, View } from 'react-native';

import { Button, Sheet, TextField } from '../ui';
import { useLanguage } from '../../i18n/LanguageContext';
import { AddressAutocompleteField } from '../places/AddressAutocompleteField';
import { isSelectedPlace } from '../../places/addressPlaces';
import { MEDIA_PICKING_SUPPORTED, pickImage, type PickedMedia } from '../../chat/pickMedia';
import { SettingsToggleRow } from '../app';
import { useGochaTheme } from '../../theme';

export type GroupPostKind = 'offer' | 'poll' | 'rsvp';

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
};

type Props = {
  kind: GroupPostKind | null;
  onClose: () => void;
  onSubmit: (draft: GroupPostDraft) => Promise<void>;
};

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
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const heading =
    kind === 'offer'
      ? t('chat.post.offer')
      : kind === 'poll'
        ? t('chat.post.poll')
        : kind === 'rsvp'
          ? t('chat.post.rsvp')
          : '';

  async function choosePhoto() {
    const picked = await pickImage();
    if (picked) {
      setImage(picked);
    }
  }

  async function submit() {
    if (!kind) return;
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
      setError(err instanceof Error ? err.message : t('chat.post.failed'));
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

      {error ? (
        <Text
          accessibilityRole="alert"
          style={[theme.text.caption, { color: colors.dangerText, fontFamily: theme.typography.sans, marginBottom: spacing.sm }]}>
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
});
