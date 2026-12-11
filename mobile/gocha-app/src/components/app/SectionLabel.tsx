import { Text } from 'react-native';

import { useGochaTheme } from '../../theme';

type Props = {
  children: string;
};

/** Small heading above a group of rows (Settings sections). */
export function SectionLabel({ children }: Props) {
  const { theme } = useGochaTheme();

  return (
    <Text
      accessibilityRole="header"
      style={[
        theme.text.small,
        {
          color: theme.colors.textSecondary,
          fontFamily: theme.typography.sans,
          textTransform: 'uppercase',
          marginBottom: theme.spacing.sm,
          paddingHorizontal: theme.spacing.xs,
        },
      ]}>
      {children}
    </Text>
  );
}
