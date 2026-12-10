# Gocha design system (slice 0)

Plan task 1A-03, plan section 6.1. Tokens live in `mobile/gocha-app/src/theme/`, base components in `mobile/gocha-app/src/components/ui/`. New 1A/1B screens are built on these. No existing screen is restyled in Phase 1, and the default theme is unchanged (light becomes the default later, per the plan).

Direction: iOS and Material conventions, compact, few components with many uses. No gradients, glow, oversized rounding or decoration in new screens.

## Tokens

Read them from the theme: `const { theme } = useGochaTheme();`

| Group | Tokens | Use |
|---|---|---|
| `theme.spacing` | `xs` 4, `sm` 8, `md` 12, `lg` 16, `xl` 24 | All padding, margin and gap. `lg` is the screen side padding. |
| `theme.text` | `title` 17/22 semibold, `body` 16/22, `label` 15/20 semibold, `caption` 13/18 | Spread into a `Text` style: `[theme.text.body, { color }]`. |
| `theme.radii` | `control` 10 (buttons, inputs), `card` 14, `sheet` 16, `pill` 999 | Corner radius. |
| `theme.sizes` | `touch` 44, `controlSm` 36, `header` 56, `icon` 20, `iconLg` 24 | Control heights and icon sizes. |
| `theme.colors` | existing 24 tokens, plus `primaryText` and `scrim` | See below. |

Colours to use in new code:

- Text: `cardForeground` (main), `mutedForeground` (secondary). Not `foreground`, which is the legacy neon green.
- Surfaces: `background` (screen), `card` (grouped content, sheets), `muted` (pressed state, secondary button), `input`.
- Lines: `border`, drawn at `StyleSheet.hairlineWidth`.
- Brand: `primary` (`#1B00D8`) as a fill with `primaryForeground` on top. For brand-coloured text, icons and focus borders use `primaryText`: it equals `primary` in light and is lightened (`#8f80ff`) in dark, where `#1B00D8` on a dark surface is unreadable.
- `destructive` / `destructiveForeground` for delete and leave actions. `scrim` behind sheets.

The older tokens (`spacing.screen/section/stack`, `typography.title/body/caption/label`, `radius`, `shadow`) stay for existing screens. Do not use them in new code.

## Components

`import { Button, ListRow, ScreenHeader, Sheet, TextField } from '../components/ui';` (adjust the relative path). Props are documented in each file.

- **Button** `label`, `onPress`, `variant` (`primary` | `secondary` | `ghost` | `destructive`), `size` (`medium` 44 | `small` 36), `loading`, `disabled`, `icon`, `fullWidth`. One `primary` per screen or sheet. `ghost` for low-emphasis and header actions. `destructive` only for the confirming action.
- **ListRow** `title`, `subtitle`, `icon` or `left`, `value`, `right`, `chevron`, `onPress`, `destructive`, `disabled`, `divider`. For settings, pickers and simple lists. A row with a `Switch` in `right` gets no `onPress`. Set `divider={false}` on the last row of a group.
- **ScreenHeader** `title`, `subtitle`, `onBack` + `backLabel`, `right`, `border`. Put it first inside `ScreenContainer`, which supplies the top safe area. iOS centres the title; Android and web align it to the start.
- **Sheet** `visible`, `onClose`, `closeLabel`, `title`, `children`, `padded`, `footer`, `onDismiss`. Bottom sheet for a short task or choice. Content scrolls; `footer` holds one or two `fullWidth` buttons. Use `padded={false}` when the content is `ListRow`s.
- **TextField** all `TextInput` props, plus `label`, `helperText`, `error`, `icon`, `right`, `disabled`, `ref`. Always give a `label` (or an `accessibilityLabel`). `error` replaces `helperText`.

```tsx
<ScreenContainer>
  <ScreenHeader title={t('x.title')} onBack={navigation.goBack} backLabel={t('x.back')} />
  <ListRow title={t('x.language')} value="English" chevron onPress={openPicker} />
  <TextField label={t('x.name')} value={name} onChangeText={setName} error={nameError} />
  <Button label={t('x.save')} onPress={save} loading={saving} fullWidth />
</ScreenContainer>
```

## Rules

1. No hard-coded colours, spacing, font sizes or radii in new code. Use the tokens above.
2. Use a base component before writing a `Pressable` or `TextInput` by hand. If a variant is missing, add it to the component, not to the screen.
3. Every visible or spoken string goes through `t()`. The components take labels as props (`label`, `backLabel`, `closeLabel`) and contain no text of their own.
4. Touch targets are at least 44 pt. Icon-only buttons need an `accessibilityLabel`.
5. Do not set fixed heights on anything that contains text; use `minHeight` so large system font sizes still fit.
6. RTL: use `paddingStart` / `paddingEnd` / `marginStart` / `marginEnd`, never left/right. Rows mirror on their own.
7. Light and dark: check both. Never branch on `theme.mode` in a screen; pick the right colour token.
8. Web and native are one implementation. Add a `.web.tsx` twin only for DOM mechanics, and then change both files together.
9. Icons are Ionicons by name (`IconName` type). Use the outline style for rows and inputs.
10. No tests for these components (owner's testing rule). Check new screens by hand on iOS, Android and web.

## Not in slice 0

`Avatar`, `Badge`, `Chip`, `EmptyState`, `Banner`, `SegmentedControl`, `Skeleton` and `StructuredCard` come in Phase 2 (plan 6.1, 6.2). Elevation tokens are not added yet because nothing uses them. `Sheet` has no drag-to-dismiss and fades in rather than slides.
