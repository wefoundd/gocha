import { useMemo } from 'react';
import { View, type ImageStyle, type StyleProp } from 'react-native';

import { profileAvatarInitials } from '../../branding/characterAvatarCore';
import { Avatar } from '../ui/Avatar';

type Props = {
  avatarUrl?: string | null;
  displayName?: string | null;
  email?: string | null;
  userId?: number;
  size?: number;
  /** @deprecated Kept for older callers; the size comes from `size`. */
  style?: StyleProp<ImageStyle>;
  /** Spoken label; defaults to the display name. */
  accessibilityLabel?: string;
};

/**
 * The signed-in person's (or a status author's) photo, on the design-system
 * `Avatar`: raster photo, else initials. Never passes an SVG to `Image`
 * (it crashes Android); the Avatar falls back to initials for those.
 */
export function ProfileAvatar({ avatarUrl, displayName, size = 56, accessibilityLabel }: Props) {
  const initials = useMemo(() => profileAvatarInitials(displayName), [displayName]);

  return (
    <View pointerEvents="none">
      <Avatar
        name={displayName || initials}
        initials={initials}
        uri={avatarUrl}
        size={size}
        accessibilityLabel={accessibilityLabel}
      />
    </View>
  );
}
