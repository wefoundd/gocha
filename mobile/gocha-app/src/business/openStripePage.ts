import { Linking } from 'react-native';

/**
 * Opens a Stripe page (hosted onboarding, the Stripe Dashboard) in the system
 * browser. Stripe-hosted onboarding does not work in an embedded web view
 * (docs/design/payments-stripe.md section 1.3). The payments screen reads the
 * account again when the app comes back to the front.
 */
export async function openStripePage(url: string, _kind: 'onboarding' | 'dashboard'): Promise<void> {
  await Linking.openURL(url);
}
