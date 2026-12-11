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

  // Initials always render; a stored SVG avatar is laid on top, so a slow or
  // broken image never leaves an empty circle.
  return (
    <div
      style={{
        pointerEvents: 'none',
        flexShrink: 0,
        display: 'flex',
        position: 'relative',
        width: size,
        height: size,
        ...style,
      }}
    >
      <Avatar
        name={displayName || initials}
        initials={initials}
        uri={svgUri ? null : avatarUrl}
        size={size}
        accessibilityLabel={accessibilityLabel}
      />
      {svgUri ? (
        <img
          alt=""
          aria-hidden
          src={svgUri}
          onError={() => setFailed(true)}
          style={{
            position: 'absolute',
            inset: 0,
            width: size,
            height: size,
            borderRadius: theme.radii.avatar,
            objectFit: 'cover',
            display: 'block',
          }}
        />
      ) : null}
    </div>
  );
}
