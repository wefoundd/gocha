import { useMemo, useState } from 'react';
import type { CSSProperties } from 'react';

import { isSvgAvatarUrl, profileAvatarInitials } from '../../branding/characterAvatarCore';
import { useGochaTheme } from '../../theme';
import { Avatar } from '../ui/Avatar';

type Props = {
  avatarUrl?: string | null;
  displayName?: string | null;
  email?: string | null;
  userId?: number;
  size?: number;
  style?: CSSProperties;
  /** Spoken label; defaults to the display name. */
  accessibilityLabel?: string;
};

/**
 * Web twin of ProfileAvatar. Same look as native (design-system `Avatar`:
 * photo, else initials); the only DOM difference is that a stored SVG avatar
 * is shown through <img>, which browsers render safely.
 */
export function ProfileAvatar({
  avatarUrl,
  displayName,
  size = 56,
  style,
  accessibilityLabel,
}: Props) {
  const { theme } = useGochaTheme();
  const [failed, setFailed] = useState(false);
  const initials = useMemo(() => profileAvatarInitials(displayName), [displayName]);
  const svgUri = avatarUrl && !failed && isSvgAvatarUrl(avatarUrl) ? avatarUrl : null;

  if (svgUri) {
    return (
      <img
        alt={accessibilityLabel ?? displayName ?? ''}
        src={svgUri}
        onError={() => setFailed(true)}
        style={{
          width: size,
          height: size,
          borderRadius: theme.radii.avatar,
          backgroundColor: theme.colors.surfaceAlt,
          objectFit: 'cover',
          display: 'block',
          flexShrink: 0,
          pointerEvents: 'none',
          ...style,
        }}
      />
    );
  }

  return (
    <div style={{ pointerEvents: 'none', flexShrink: 0, display: 'flex' }}>
      <Avatar
        name={displayName || initials}
        initials={initials}
        uri={avatarUrl}
        size={size}
        accessibilityLabel={accessibilityLabel}
      />
    </div>
  );
}
