/**
 * Component gallery for visual QA of the design system (plan 6.1, task 2-01).
 *
 * DEV ONLY. Registered and linked only when `__DEV__` is true, so release
 * builds (store apps and the production web bundle) never contain a route to
 * it. The sample text below is fixture text for checking layout, not product
 * copy, so it does not go through `t()`.
 */
import { useState, type ReactNode } from 'react';
import { ScrollView, StyleSheet, Switch, Text, useWindowDimensions, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';

import { ScreenContainer } from '../../components/app/ScreenContainer';
import {
  Avatar,
  Badge,
  Banner,
  Button,
  Chip,
  EmptyState,
  IconButton,
  ListRow,
  ScreenHeader,
  SegmentedControl,
  Skeleton,
  SkeletonRow,
  TextField,
} from '../../components/ui';
import { UiDirectionContext } from '../../components/ui/internal';
import { ThemeProvider, useGochaTheme, type ThemeMode } from '../../theme';

type Direction = 'ltr' | 'rtl';
type ThemeChoice = ThemeMode | 'both';

const SAMPLE = {
  ltr: {
    name: 'Maya Cohen',
    group: 'Neighbours',
    long: 'A longer line of text that wraps onto a second line to check spacing and alignment.',
  },
  rtl: {
    name: 'ليلى حداد',
    group: 'الجيران',
    long: 'سطر أطول من النص يلتف إلى سطر ثانٍ للتحقق من التباعد والمحاذاة.',
  },
};

function Section({ title, children }: { title: string; children: ReactNode }) {
  const { theme } = useGochaTheme();
  return (
    <View style={{ gap: theme.spacing.sm, paddingVertical: theme.spacing.md }}>
      <Text
        accessibilityRole="header"
        style={[theme.text.caption, { color: theme.colors.textSecondary, fontWeight: '600' }]}>
        {title}
      </Text>
      {children}
    </View>
  );
}

function Wrap({ children }: { children: ReactNode }) {
  const { theme } = useGochaTheme();
  return <View style={[styles.wrap, { gap: theme.spacing.sm }]}>{children}</View>;
}

function Panel({ direction }: { direction: Direction }) {
  const { theme, mode } = useGochaTheme();
  const { colors, spacing, radii } = theme;
  const s = SAMPLE[direction];
  const [segment, setSegment] = useState<'all' | 'groups' | 'unread'>('all');
  const [chips, setChips] = useState<string[]>(['nearby']);
  const [toggle, setToggle] = useState(true);
  const [banner, setBanner] = useState(true);
  const [name, setName] = useState('');
  const toggleChip = (id: string) =>
    setChips((cur) => (cur.includes(id) ? cur.filter((c) => c !== id) : [...cur, id]));

  return (
    <UiDirectionContext.Provider value={direction}>
      <View
        style={{
          direction,
          backgroundColor: colors.background,
          padding: spacing.lg,
          borderRadius: radii.card,
          borderWidth: StyleSheet.hairlineWidth,
          borderColor: colors.border,
        }}>
        <Text style={[theme.text.title, { color: colors.text }]}>
          {mode} · {direction.toUpperCase()}
        </Text>

        <Section title="Colours">
          <Wrap>
            {(
              [
                'background',
                'surface',
                'surfaceAlt',
                'text',
                'textSecondary',
                'border',
                'primary',
                'primaryText',
                'primarySoft',
                'danger',
                'dangerText',
                'success',
                'warning',
                'badge',
              ] as const
            ).map((key) => (
              <View key={key} style={{ alignItems: 'center', gap: spacing.xs, width: 72 }}>
                <View
                  style={{
                    width: 40,
                    height: 40,
                    borderRadius: radii.control,
                    backgroundColor: colors[key],
                    borderWidth: StyleSheet.hairlineWidth,
                    borderColor: colors.border,
                  }}
                />
                <Text numberOfLines={1} style={[theme.text.small, { color: colors.textSecondary }]}>
                  {key}
                </Text>
              </View>
            ))}
          </Wrap>
        </Section>

        <Section title="Type scale">
          {(['largeTitle', 'title', 'body', 'label', 'caption', 'small'] as const).map((key) => (
            <Text key={key} style={[theme.text[key], { color: colors.text }]}>
              {key} {theme.text[key].fontSize}/{theme.text[key].lineHeight}
            </Text>
          ))}
        </Section>

        <Section title="Button">
          <Wrap>
            <Button label="Primary" onPress={() => {}} />
            <Button label="Secondary" variant="secondary" onPress={() => {}} />
            <Button label="Ghost" variant="ghost" onPress={() => {}} />
            <Button label="Delete" variant="destructive" onPress={() => {}} />
            <Button label="Small" size="small" icon="add" onPress={() => {}} />
            <Button label="Loading" loading onPress={() => {}} />
            <Button label="Disabled" disabled onPress={() => {}} />
          </Wrap>
        </Section>

        <Section title="IconButton">
          <Wrap>
            <IconButton icon="search" accessibilityLabel="Search" onPress={() => {}} />
            <IconButton icon="call" variant="primary" size="large" caption="Call" accessibilityLabel="Call" onPress={() => {}} />
            <IconButton icon="mic-off" variant="secondary" size="large" caption="Mute" accessibilityLabel="Mute" onPress={() => {}} />
            <IconButton icon="call" variant="destructive" size="large" caption="End" accessibilityLabel="End" onPress={() => {}} />
          </Wrap>
        </Section>

        <Section title="Avatar">
          <Wrap>
            <Avatar name={s.name} size="small" />
            <Avatar name={s.name} />
            <Avatar name={s.group} size="large" />
            <Avatar name={s.name} uri="https://invalid.example/broken.jpg" size="large" />
          </Wrap>
        </Section>

        <Section title="Badge">
          <Wrap>
            <Badge count={3} accessibilityLabel="3 unread" />
            <Badge count={42} tone="primary" />
            <Badge count={120} />
            <Badge count={7} tone="neutral" />
            <Badge dot />
            <Badge dot tone="primary" />
          </Wrap>
        </Section>

        <Section title="Chip">
          <Wrap>
            {[
              { id: 'nearby', label: 'Nearby', icon: 'location-outline' as const },
              { id: 'open', label: 'Open now' },
              { id: 'free', label: 'Free' },
            ].map((chip) => (
              <Chip
                key={chip.id}
                label={chip.label}
                icon={chip.icon}
                selected={chips.includes(chip.id)}
                onPress={() => toggleChip(chip.id)}
              />
            ))}
            <Chip label={s.name} onRemove={() => {}} removeLabel={`Remove ${s.name}`} />
            <Chip label="Disabled" disabled onPress={() => {}} />
          </Wrap>
        </Section>

        <Section title="SegmentedControl">
          <SegmentedControl
            accessibilityLabel="Filter chats"
            value={segment}
            onChange={setSegment}
            options={[
              { value: 'all', label: 'All' },
              { value: 'groups', label: 'Groups' },
              { value: 'unread', label: 'Unread' },
            ]}
          />
        </Section>

        <Section title="Banner">
          {banner ? (
            <Banner
              message="You are offline. Messages send when you reconnect."
              onDismiss={() => setBanner(false)}
              dismissLabel="Dismiss"
            />
          ) : (
            <Button label="Show banner" variant="ghost" size="small" onPress={() => setBanner(true)} />
          )}
          <Banner tone="warning" title="Microphone off" message={s.long} actionLabel="Open settings" onAction={() => {}} />
          <Banner tone="error" message="Could not load messages." actionLabel="Retry" onAction={() => {}} />
          <Banner tone="success" message="Saved." />
        </Section>

        <Section title="ListRow">
          <View style={{ backgroundColor: colors.surface, borderRadius: radii.card, overflow: 'hidden' }}>
            <ListRow
              title={s.name}
              subtitle={s.long}
              numberOfLines={1}
              left={<Avatar name={s.name} decorative />}
              right={<Badge count={2} accessibilityLabel="2 unread" />}
              onPress={() => {}}
            />
            <ListRow title="Language" icon="language-outline" value="English" chevron onPress={() => {}} />
            <ListRow
              title="Notifications"
              icon="notifications-outline"
              right={<Switch value={toggle} onValueChange={setToggle} />}
            />
            <ListRow title="Leave group" icon="exit-outline" destructive divider={false} onPress={() => {}} />
          </View>
        </Section>

        <Section title="TextField">
          <TextField label="Display name" value={name} onChangeText={setName} placeholder={s.name} helperText="Shown to your contacts." />
          <TextField label="Username" value="maya" error="This username is taken." onChangeText={() => {}} />
        </Section>

        <Section title="Skeleton">
          <View style={{ backgroundColor: colors.surface, borderRadius: radii.card }}>
            <SkeletonRow />
            <SkeletonRow />
          </View>
          <Skeleton variant="block" height={96} />
        </Section>

        <Section title="EmptyState">
          <View style={{ backgroundColor: colors.surface, borderRadius: radii.card }}>
            <EmptyState
              icon="chatbubbles-outline"
              title="No chats yet"
              message="Start a conversation with someone in your contacts."
              actionLabel="New chat"
              onAction={() => {}}
            />
          </View>
        </Section>
      </View>
    </UiDirectionContext.Provider>
  );
}

export function ComponentGalleryScreen() {
  const navigation = useNavigation();
  const { mode } = useGochaTheme();
  const { width } = useWindowDimensions();
  const [themeChoice, setThemeChoice] = useState<ThemeChoice>(mode);
  const [direction, setDirection] = useState<Direction>('ltr');
  const modes: ThemeMode[] = themeChoice === 'both' ? ['light', 'dark'] : [themeChoice];
  const sideBySide = modes.length > 1 && width >= 760;

  return (
    <ScreenContainer>
      <ScreenHeader title="Component gallery" subtitle="Dev only" onBack={navigation.goBack} backLabel="Back" border />
      <ScrollView contentContainerStyle={{ padding: 16, gap: 12 }}>
        <SegmentedControl
          accessibilityLabel="Theme"
          value={themeChoice}
          onChange={setThemeChoice}
          options={[
            { value: 'light', label: 'Light' },
            { value: 'dark', label: 'Dark' },
            { value: 'both', label: 'Both' },
          ]}
        />
        <SegmentedControl
          accessibilityLabel="Direction"
          value={direction}
          onChange={setDirection}
          options={[
            { value: 'ltr', label: 'LTR' },
            { value: 'rtl', label: 'RTL' },
          ]}
        />
        <View style={{ flexDirection: sideBySide ? 'row' : 'column', gap: 12, alignItems: 'flex-start' }}>
          {modes.map((m) => (
            <View key={m} style={sideBySide ? styles.half : styles.full}>
              <ThemeProvider initialMode={m}>
                <Panel direction={direction} />
              </ThemeProvider>
            </View>
          ))}
        </View>
      </ScrollView>
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  wrap: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center' },
  half: { flex: 1, minWidth: 0 },
  full: { alignSelf: 'stretch' },
});
