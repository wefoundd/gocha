/**
 * Native has no payment sheet yet (3-15): `@stripe/stripe-react-native`
 * waits on the owner-approved native build check, and `startOrderPayment`
 * answers `unavailable` without opening anything (`commerce/payment.ts`).
 * The web twin renders Stripe's Payment Element.
 */
export function PaymentSheetHost() {
  return null;
}
