import { useEffect, useState } from 'react';
import { View } from 'react-native';

import { checkItem, type ReviewItem } from '../../business/aiDraftReview';
import type { CatalogCurrencyOption } from '../../business/catalogApi';
import type { DraftErrors, ItemDraft } from '../../business/catalogDraft';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Banner, Button, Sheet } from '../ui';
import { CatalogItemFields } from './CatalogItemFields';

type Props = {
  visible: boolean;
  onClose: () => void;
  item: ReviewItem | null;
  /** The one currency every approved item is created in (picked on the review screen). */
  currency: string;
  decimals: number;
  currencies: CatalogCurrencyOption[];
  limits: { minDurationMinutes: number; maxDurationMinutes: number; maxPriceMinor: number };
  /** A message from the server for this item after a refused approval. */
  serverError?: string | null;
  onSave: (draft: ItemDraft) => void;
};

/**
 * Edit one AI draft item before approval (3-06). Same fields as the catalog
 * editor, minus photo, stock and availability (items are created available;
 * those are set in the catalog afterwards). Nothing is saved to the server
 * here: the review screen sends everything in one approve call.
 */
export function DraftItemSheet({ visible, onClose, item, currency, decimals, currencies, limits, serverError, onSave }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { spacing } = theme;
  const [draft, setDraft] = useState<ItemDraft | null>(null);
  const [errors, setErrors] = useState<DraftErrors>({});

  useEffect(() => {
    if (!visible || !item) return;
    setDraft({ ...item.draft, currency });
    setErrors({});
    // Reset only when the sheet opens for an item.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [visible, item?.key]);

  function done() {
    if (!item || !draft) return;
    const { errors: found } = checkItem({ ...item, draft }, decimals, limits.maxPriceMinor);
    if (Object.keys(found).length > 0) {
      setErrors(found);
      return;
    }
    onSave(draft);
  }

  return (
    <Sheet
      visible={visible && item !== null && draft !== null}
      onClose={onClose}
      closeLabel={t('common.close')}
      title={t('aiSetup.item.title')}
      footer={<Button label={t('aiSetup.item.done')} fullWidth onPress={done} />}>
      {draft ? (
        <View style={{ gap: spacing.lg, paddingBottom: spacing.lg }}>
          <Banner tone="info" message={t('aiSetup.item.note')} />
          {serverError ? <Banner tone="error" message={serverError} /> : null}
          <CatalogItemFields
            draft={draft}
            setDraft={(update) => setDraft((prev) => (prev ? update(prev) : prev))}
            errors={errors}
            decimals={decimals}
            currencies={currencies}
            currencyLocked
            currencyLockedNote={t('aiSetup.item.currencyNote').replace('{currency}', currency)}
            limits={limits}
            inventory={false}
          />
        </View>
      ) : null}
    </Sheet>
  );
}
