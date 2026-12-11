import { Text, View } from 'react-native';

import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Button, Sheet } from '../ui';

export type ConfirmChoice = {
  key: string;
  label: string;
  /** Destructive fill for the main cancel; secondary for the others. */
  variant: 'destructive' | 'secondary' | 'primary';
  onPress: () => void;
};

type Props = {
  visible: boolean;
  title: string;
  /** Short lines under the title, e.g. the refund note. */
  lines: string[];
  choices: ConfirmChoice[];
  busy?: boolean;
  onClose: () => void;
};

/**
 * The confirmation in front of a cancel, decline or the customer's own cancel
 * (3-12): what happens to the money, then one button per choice and "Keep it".
 */
export function OrderConfirmSheet({ visible, title, lines, choices, busy = false, onClose }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing } = theme;
  return (
    <Sheet
      visible={visible}
      onClose={onClose}
      closeLabel={t('common.close')}
      title={title}
      footer={
        <View style={{ gap: spacing.sm }}>
          {choices.map((choice) => (
            <Button
              key={choice.key}
              label={choice.label}
              variant={choice.variant}
              fullWidth
              disabled={busy}
              onPress={choice.onPress}
            />
          ))}
          <Button label={t('orders.keep')} variant="ghost" fullWidth disabled={busy} onPress={onClose} />
        </View>
      }>
      <View style={{ gap: spacing.sm, paddingBottom: spacing.md }}>
        {lines.map((text) => (
          <Text
            key={text}
            style={[theme.text.body, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
            {text}
          </Text>
        ))}
      </View>
    </Sheet>
  );
}
