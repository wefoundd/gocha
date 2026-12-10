import { Platform } from 'react-native';

/**
 * Device token expiry and rotation are for native builds. Web authenticates
 * with the cookie session and its stored tokens are left as they are, so the
 * web client never announces the capability. See docs/design/auth-tokens.md.
 */
export const TOKEN_ROTATION_SUPPORTED = Platform.OS !== 'web';
