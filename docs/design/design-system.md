# Gocha design system

Plan section 6.1. Slice 0 came in 1A-03; tokens and the remaining base components in 2-01. Tokens live in `mobile/gocha-app/src/theme/`, components in `mobile/gocha-app/src/components/ui/`. Screens move onto them in 2-03; until then, older screens use the legacy colour names, which now map onto the new palette.

Direction: iOS and Material conventions, compact, few components with many uses. No gradients, glow, neon, glass or invented controls. Mockups are ideas only.

## Theme

- **Light is the default.** The choice is saved per device under `gocha.theme.mode.v1` and written only by Settings → Appearance. No saved value means the person never chose, so they get light. A saved `dark` or `light` is kept as it is. Logic: `themeModeFromStored` in `theme/themeStore.ts`, tested in `__tests__/themePalette.test.ts`.
- Web paints the saved theme before the app loads (inline script in `web/index.html`).
- Read tokens with `const { theme } = useGochaTheme();`. Never branch on `theme.mode` in a screen; pick the right token.
- `<ThemeProvider initialMode="dark">` is a scoped preview (gallery, tests): it never saves or repaints the page.

## Colours (`theme.colors`)

| Token | Use | Light | Dark |
|---|---|---|---|
| `background` | screen | `#f4f4f7` | `#0f0f12` |
| `surface` | cards, sheets, rows, inputs, headers | `#ffffff` | `#1b1b20` |
| `surfaceAlt` | pressed rows, secondary buttons, segmented track, skeletons | `#ebebf0` | `#29292f` |
| `text` / `textSecondary` | main / secondary text and icons | `#16151c` / `#5b5a66` | `#f2f2f5` / `#a9a8b3` |
| `border` | hairlines (`StyleSheet.hairlineWidth`) | `#d6d5de` | `#3a3a43` |
| `primary` + `onPrimary` | brand fill and the text on it | `#1B00D8` + white | same |
| `primaryText` | brand text, icons, links, focus | `#1B00D8` | `#aaa0ff` |
| `primarySoft` | selected chip, info banner, initials avatar | `#ebe8fd` | `#26214f` |
| `danger` + `onDanger` | destructive fill | `#c62828` + white | same |
| `dangerText`, `dangerSoft` | error text and icons, error banner | `#c62828`, `#fdecec` | `#ff8a80`, `#3b1c1e` |
| `success`, `successSoft` / `warning`, `warningSoft` | status text and icons, banners | `#1d7a34` / `#8a5300` | `#6fcf87` / `#f0b44a` |
| `badge` + `onBadge` | unread count | `#d32f2f` + white | same |
| `scrim` | behind sheets | 45% black | 60% black |
| `media` + `onMedia`, `onMediaSecondary` | full-screen photo/video (status viewer, composer) and text on it | black + white, `#c4c4cc` | same |
| `mediaScrim`, `mediaTrack` | dark plate over media, unfilled progress track | 72% black, 30% white | same |

Fill and text are separate tokens on purpose: in dark mode `#1B00D8` or a red that carries white text is unreadable as text on a dark surface.

**Contrast (WCAG AA, checked by the test).** All text pairs are at least 4.5:1, in both modes. Lowest: `onBadge`/`badge` 4.98, `dangerText`/`dangerSoft` 4.92 (light), `textSecondary`/`surfaceAlt` 5.70 (light). `text` on any surface is 12.9 to 18.1. `onPrimary`/`primary` 10.3. The one known exception is the `#1B00D8` fill against the dark background (1.9:1); dark primary buttons are identified by their white label, and brand text uses `primaryText`.

**Legacy names.** `foreground`, `card`, `cardForeground`, `muted`, `mutedForeground`, `primaryForeground`, `destructive`, `destructiveForeground`, `secondary`, `accent`, `input`, `ring`, `popover*`, `chart1-5` are marked `@deprecated` and point at the tokens above (`foreground` is no longer neon green; `destructive` is `dangerText` because old screens use it as text; `accent` is `badge`; `secondary` is a calm blue fill). `neonShadowStyle` now gives a plain drop shadow. Do not use any of them in new code.

## Other tokens

| Group | Tokens |
|---|---|
| `theme.spacing` | `xs` 4, `sm` 8, `md` 12, `lg` 16 (screen side padding), `xl` 24 |
| `theme.text` | `largeTitle` 28/34 bold, `title` 17/22 semibold, `body` 16/22, `label` 15/20 semibold, `caption` 13/18, `small` 12/16 semibold. System fonts (SF, Roboto, system-ui). Spread into a `Text` style. |
| `theme.radii` | `control` 10, `card` 14, `sheet` 16, `pill` 999 |
| `theme.sizes` | `touch` 44, `controlSm` 36, `header` 56, `icon` 20, `iconLg` 24, `avatarSm/Md/Lg` 32/40/56 |
| `theme.elevation` | `none`, `low` (raised card, selected segment), `high` (menus, popovers). `boxShadow`, so it works on iOS, Android and web. On dark, pair with `border`. |

The older `spacing.screen/section/stack`, `typography.*` sizes, `radius` and `shadow` stay for existing screens only.

## Components

`import { Avatar, Badge, Banner, Button, Chip, … } from '../components/ui';` Props are documented in each file.

| Component | Use |
|---|---|
| `Button` | `primary` (one per screen), `secondary`, `ghost`, `destructive`; `medium` 44 or `small` 36 + hit slop. |
| `IconButton` | Icon-only, 44 header action or 56 round call control. Always an `accessibilityLabel`. |
| `ListRow` | Settings, pickers, simple lists. `left` takes an `Avatar`. No `onPress` when `right` is a `Switch`. |
| `ScreenHeader` | Top bar inside `ScreenContainer`. iOS centres the title. |
| `Sheet` | Bottom sheet for a short task or choice. |
| `TextField` | Labelled input with helper or error text. |
| `Avatar` | `name` (initials + spoken label), `uri`, `size` small/medium/large. Falls back to initials when the photo is missing, SVG or broken. `decorative` when the row already says the name. |
| `Badge` | `count` (`max` 99 → `99+`) or `dot`; tone `alert` (unread), `primary`, `neutral` (muted). Hidden at 0. Give `accessibilityLabel` or it is silent. |
| `Checkbox` | A tick box with a wrapping label (3-07: the photo rights statement). The whole row is the 44-high touch target, announced as a checkbox with its state. |
| `Chip` | Filter / choice (`selected`, announces it) or input chip (`onRemove` + `removeLabel`). Optional `onLongPress` (chat list filters: edit a custom list; suggested replies: edit before sending) and `accessibilityHint` (says what the long press does). 32 high, 44 touch. |
| `SegmentedControl` | Two to four equal options for views of the same content. Announced as a radio group. More options: chips or a picker row. |
| `Banner` | Inline `info` / `warning` / `error` / `success` message with one optional action and a close button. Errors and warnings are announced. Not a toast. |
| `EmptyState` | Icon, title, one line, one optional primary action. Empty lists, no search results. |
| `Switch` | Themed on/off (brand track, white thumb). Use instead of the React Native `Switch`: it fixes the web teal thumb and the web RTL thumb position. |
| `Skeleton`, `SkeletonRow` | Loading placeholders (`line`, `circle`, `block`; a `ListRow`-shaped row). Pulse, still under Reduce Motion. Mark the container busy with a spoken "Loading". |

`StructuredCard` is plan 6.2 (task 2-02).

**Settings layout (2-03).** `components/app/SettingsGroup.tsx`: `SettingsPage` (ScreenContainer + `ScreenHeader` with back + scroll, centred 720 column, optional intro and keyboard avoidance) and `SettingsGroup` (inset grouped surface with an optional section title and footer) holding `ListRow`s. Every Settings sub-screen uses them. Chat label colours come from `LABEL_SWATCHES` in `theme/palette.ts`.

**Chats (2-03 batch C).**
- List rows (`ChatListItem`): 48 avatar, name `text.label`, preview `textSecondary`, date `primaryText` and bold when unread, ui `Badge` (`alert`, `neutral` when muted, `dot` when marked unread), hairline under the content (`divider={false}` for the last row in a grouped card).
- Header: `largeTitle`, account logo at the start, icon actions at the end; the new chat menu uses the `create-outline` trigger, chat options use `ellipsis-vertical`.
- Bubbles: outgoing `primary` fill + `onPrimary` text, incoming `surface` + `text` on a `background` list. The tail corner (spacing.xs radius) is a physical corner, because the message list is forced LTR. Group sender names `text.small` in `primaryText`, shown once per run. Read ticks `primaryText`.
- Date separators: a `surface` pill with a hairline, Today / Yesterday / long date.
- Composer: `surfaceAlt` pill (focus border `primaryText`), inline icons `textSecondary`, send is a filled `primary` circle with an `onPrimary` icon, mirrored in RTL. Mic is `primaryText`.
- Tab bar: `surface`, filled icon + `primaryText` for the active tab, outline + `textSecondary` otherwise.
- `SearchField` (`components/app`): `surfaceAlt` field, optional clear button (`clearLabel`).
- `ActionSheet` (`components/chat`): bottom sheet of actions with optional icons, `scrim`, max width 520.

**Gallery.** Dev builds only: Settings → "Component gallery (dev)" (`src/screens/dev/ComponentGalleryScreen.tsx`). It shows every token and component in light, dark or both side by side, LTR or RTL. It is registered behind `__DEV__`, so release apps and the production web bundle have no route to it. Use it for visual QA after changing a token or component.

## Rules

1. No hard-coded colours, spacing, font sizes or radii in new code. Use the semantic tokens.
2. Use a base component before writing a `Pressable` or `TextInput` by hand. A missing variant goes into the component, not the screen.
3. Every visible or spoken string goes through `t()`. Components contain no text of their own; they take labels as props. (The dev-only gallery is the one exception.)
4. Touch targets are at least 44 pt / 48 dp, using `hitSlop` when the visual is smaller. Icon-only controls need an `accessibilityLabel`.
5. Set roles and states: `button`, `header`, `radio` + `selected`, `alert` for errors, `busy` while loading. Decorative images and skeletons are hidden from screen readers.
6. Dynamic type: no fixed heights on anything with text (`minHeight`), let rows wrap. Cap scaling (`maxFontSizeMultiplier`) only on tiny fixed pills like badge counts.
7. RTL: `paddingStart/End`, `marginStart/End`, never left/right. Flex rows mirror on their own; directional glyphs (back, chevron) use `useIsRtl()`. Check a screen in Arabic or Hebrew.
8. Light and dark: check both. Text colours come from `text`, `textSecondary`, `primaryText`, `dangerText`, `success`, `warning`; fills from `primary`, `danger`, `badge`, `surface*`.
9. Web and native are one implementation. A `.web.tsx` twin only for DOM mechanics, changed together with the native file.
10. Icons are Ionicons by name (`IconName`), outline style in rows and inputs.
11. Tests: only the palette contrast and theme-default logic are tested (owner's rule: no UI tests). Check screens by hand on iOS, Android and web.
