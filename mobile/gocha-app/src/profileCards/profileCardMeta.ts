import type { ProfileCardSummary, ProfileCardType, ProfileCardVisibility } from '../api/client';

export const PROFILE_CARD_TYPES: {
  type: ProfileCardType;
  label: string;
  description: string;
  icon: 'briefcase-outline' | 'heart-outline' | 'grid-outline';
}[] = [
  {
    type: 'professional',
    label: 'Professional',
    description: 'Work, experience, skills and résumé.',
    icon: 'briefcase-outline',
  },
  {
    type: 'match',
    label: 'Match',
    description: 'Personal details, background and references.',
    icon: 'heart-outline',
  },
  {
    type: 'custom',
    label: 'Custom',
    description: 'Create a profile for anything else.',
    icon: 'grid-outline',
  },
];

export function profileCardIcon(type: ProfileCardType): 'briefcase-outline' | 'heart-outline' | 'grid-outline' {
  return PROFILE_CARD_TYPES.find((item) => item.type === type)?.icon ?? 'grid-outline';
}

export function visibilityLabel(visibility: ProfileCardVisibility): string {
  switch (visibility) {
    case 'public':
      return 'Public profile';
    case 'private':
      return 'Private profile';
    default:
      return 'Private profile';
  }
}

export function cardActionLabel(card: ProfileCardSummary): string | null {
  if (card.canView) {
    return 'View';
  }
  if (card.accessStatus === 'pending') {
    return 'Request pending';
  }
  if (card.visibility === 'request') {
    return 'Request access';
  }
  return null;
}

/** Translation keys for the labels above (the English helpers stay for tests and fallbacks). */
export function profileCardTypeKeys(type: ProfileCardType): {
  label: 'profileCards.typeProfessional' | 'profileCards.typeMatch' | 'profileCards.typeCustom';
  description:
    | 'profileCards.typeProfessionalHint'
    | 'profileCards.typeMatchHint'
    | 'profileCards.typeCustomHint';
} {
  switch (type) {
    case 'professional':
      return { label: 'profileCards.typeProfessional', description: 'profileCards.typeProfessionalHint' };
    case 'match':
      return { label: 'profileCards.typeMatch', description: 'profileCards.typeMatchHint' };
    default:
      return { label: 'profileCards.typeCustom', description: 'profileCards.typeCustomHint' };
  }
}

export function visibilityLabelKey(
  visibility: ProfileCardVisibility,
): 'profileCards.publicProfile' | 'profileCards.privateProfile' {
  return visibility === 'public' ? 'profileCards.publicProfile' : 'profileCards.privateProfile';
}

/** Same decision as `cardActionLabel`, as a translation key. */
export function cardActionKey(
  card: ProfileCardSummary,
): 'profileCards.view' | 'profileCards.requestPending' | 'profileCards.requestAccess' | null {
  switch (cardActionLabel(card)) {
    case 'View':
      return 'profileCards.view';
    case 'Request pending':
      return 'profileCards.requestPending';
    case 'Request access':
      return 'profileCards.requestAccess';
    default:
      return null;
  }
}
