/**
 * Web twin of `openStripePage.ts`. Onboarding replaces the app in this tab:
 * the link is made after a server call, so a new tab would be blocked as a
 * pop-up, and Stripe's return route brings the owner back to this listing's
 * payments screen (`/?payments=return&business={id}`). The Dashboard opens in
 * a new tab next to the app.
 */
export async function openStripePage(url: string, kind: 'onboarding' | 'dashboard'): Promise<void> {
  if (kind === 'onboarding') {
    window.location.assign(url);
    return;
  }
  window.open(url, '_blank', 'noopener,noreferrer');
}
