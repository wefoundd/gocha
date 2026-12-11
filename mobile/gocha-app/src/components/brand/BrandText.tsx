import { Text, type TextProps, type TextStyle } from 'react-native';

import { useGochaTheme, type GochaTheme } from '../../theme';

type BrandTextVariant = 'title' | 'body' | 'caption' | 'label' | 'display' | 'mono';

type Props = TextProps & {
  variant?: BrandTextVariant;
  muted?: boolean;
};

/** Variant → design-system type step (`theme.text`). */
function variantStyle(theme: GochaTheme, variant: BrandTextVariant): TextStyle {
  const { text, typography } = theme;
  switch (variant) {
    case 'display':
    case 'title':
      return { ...text.largeTitle, fontFamily: typography.sans };
    case 'caption':
      return { ...text.caption, fontFamily: typography.sans };
    case 'label':
      return { ...text.small, fontFamily: typography.sans, textTransform: 'uppercase' };
    case 'mono':
      return { ...text.body, fontFamily: typography.mono };
    default:
      return { ...text.body, fontFamily: typography.sans };
  }
}

/**
 * Text on the design-system type scale. Older screens use it; new code can
 * spread `theme.text.*` into a plain `Text` instead.
 */
export function BrandText({ variant = 'body', muted = false, style, ...props }: Props) {
  const { theme } = useGochaTheme();
  const color = muted ? theme.colors.textSecondary : theme.colors.text;
  return <Text style={[variantStyle(theme, variant), { color }, style]} {...props} />;
}

export function BrandScreenTitle({ children }: { children: string }) {
  const { theme } = useGochaTheme();
  return (
    <Text
      accessibilityRole="header"
      style={[theme.text.largeTitle, { color: theme.colors.text, fontFamily: theme.typography.sans }]}>
      {children}
    </Text>
  );
}
