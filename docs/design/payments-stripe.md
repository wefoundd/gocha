# Payments with Stripe Connect (3-13)

**3-14 is built: see section 15 for what was built, the decisions taken on the way and what still needs a Stripe test account. The 3-15 web sheet and the owner's payments screen are built: section 16.**

Design for 3-14 (server) and 3-15 (payment sheet). No code, no Stripe account and no Stripe API call was made for this document. Everything was checked against docs.stripe.com and the Stripe SDK repositories on 2026-12-11; sources are in section 13, and what could not be confirmed is in section 14. It builds on `docs/design/orders.md` (3-10) and `docs/design/catalog.md` (3-09).

Settled by the client, not reopened here: Gocha takes 1% per transaction (an admin can change it), the business pays Stripe's processing fees, and payments are **direct charges** with `application_fee_amount`, so the business is the merchant of record.

## 0. Summary

| Topic | Decision |
|---|---|
| Connected account | Each business gets its own Stripe account with the **full Stripe Dashboard**. Stripe collects its fees from the business. Stripe carries losses. (The old name for this is "Standard".) |
| Onboarding | Stripe-hosted, through an Account Link opened in the system browser |
| Charge | One PaymentIntent per order, created on the business's account, with Gocha's fee as `application_fee_amount` |
| Gocha's fee | Basis points copied onto the order at creation, rounded half up in minor units |
| Paid / refunded | Only a verified webhook marks an order paid or refunded |
| Refunds | Full and partial. Gocha returns its 1% in proportion by default (admin setting, Q9) |
| Disputes | The business answers them in its Stripe Dashboard and pays for them. Gocha records them |
| Payouts | Stripe pays the business's bank automatically, daily by default. Gocha shows them read-only |
| Launch | One country and one currency (Q13) |
| App SDK | `@stripe/stripe-react-native` now requires exactly what the app has (RN 0.87, New Architecture). One iOS build risk, with a fallback (section 9) |

Money on a 20.00 order, fee 1%, where `S` is Stripe's processing fee: the customer pays 20.00; Stripe takes `S` from the business; Gocha receives 0.20; the business receives `20.00 - S - 0.20`. Gocha never holds the customer's money.

## 1. Connected account and onboarding

### 1.1 Which account

Stripe now describes an account by three properties instead of a type. The type names Standard, Express and Custom are marked legacy in the docs.

| Property | Our value | What it means |
|---|---|---|
| Who pays Stripe's fees | the connected account | Stripe takes its processing fee from the business. Gocha's `application_fee_amount` holds only Gocha's fee. Stripe charges no Connect fee to Gocha or the business in this setup |
| Who carries losses | Stripe | If a business's balance goes negative (refunds, chargebacks) and it cannot pay, Stripe covers it, not Gocha. Stripe holds no reserve on Gocha's balance |
| Dashboard | full | The business signs in at dashboard.stripe.com, sees its payments and payouts, changes its bank account, answers disputes |
| Who collects identity documents | Stripe | Follows from the two rows above. Gocha never sees or stores identity documents |

Why not the others:

- **Express dashboard / platform pays fees**: Gocha would be billed Stripe's processing fees and would have to carry losses. That is the opposite of the settled rule. Stripe's docs also say not to use direct charges on legacy Express and Custom accounts.
- **No dashboard (Custom)**: Gocha would collect identity documents and build payout and dispute screens. Far more work and more risk.

Stripe's own recommendation table for direct charges matches this choice: full dashboard, Stripe liable for negative balances, fees collected by Stripe or the platform.

These values cannot be changed after the account is created. A change means a new account.

### 1.2 Which API creates it

Stripe has two account APIs. **Accounts v2** (`POST /v2/core/accounts`) is what Stripe recommends for new platforms, and a new platform may find `POST /v1/accounts` switched off until it enables "Accounts v1 support". The stable PHP SDK (`stripe/stripe-php` 23.1.0, API version `2026-11-18.endive`) ships the v2 account and account-link services.

Plan for 3-14:

1. **Create with v2**: `dashboard: "full"`, `defaults.responsibilities.fees_collector: "stripe"`, `defaults.responsibilities.losses_collector: "stripe"`, `configuration.merchant.capabilities.card_payments.requested: true`, `identity.country`, `defaults.currency`, `contact_email`, `display_name`.
2. **Read with v1**: a v2 account ID works in v1 endpoints, and v2 accounts still send the v1 `account.updated` event. So status checks use `GET /v1/accounts/{id}` (`charges_enabled`, `payouts_enabled`, `details_submitted`, `requirements`) and one webhook handler in the classic event format. No second "thin event" pipeline.
3. **Fallback**: if step 1 or 2 misbehaves in test mode, create with v1 and controller properties instead (`controller[fees][payer]=account`, `controller[losses][payments]=stripe`, `controller[stripe_dashboard][type]=full`, `controller[requirement_collection]=stripe`, no `type`). Same behaviour, same later code. Put account creation behind one method so the switch is one file.

Decide between 1 and 3 on the first day of 3-14 with a test-mode account (section 14, item 1).

### 1.3 Onboarding flow

1. Owner taps "Set up payments" on an **approved** business. Server creates the Stripe account once (idempotency key `gocha:acct:{businessId}`), stores the ID, and prefills name, email, country and the business URL.
2. Server creates an **Account Link** (`refresh_url`, `return_url`, onboarding use case) and returns its URL. Links are single-use and expire after a few minutes, so one is created per tap and never stored or sent in a message (a link preview would burn it).
3. The app opens the URL in the **system browser**. Stripe states hosted onboarding does not work in an embedded web view. On web it is a normal redirect.
4. `refresh_url` (expired or reused link): a server route that makes a new link and redirects.
5. `return_url`: a page on `app.gocha.ai` that says "Checking your account" and sends the owner back to the app. Returning proves nothing: Stripe says it only means the flow was entered and left. The server re-reads the account.
6. Stripe-hosted onboarding requires the platform's name, icon and colour to be set in Connect settings (section 12).

### 1.4 Gating

Cached on `business_stripe_accounts` and refreshed from Stripe on `account.updated`, on return from onboarding, and on demand. The handler always re-fetches the account; it never trusts the event's copy (events can arrive out of order).

| Status shown to the owner | Rule | Paid orders |
|---|---|---|
| `not_started` | no Stripe account | refused |
| `incomplete` | `details_submitted` false, or `requirements.currently_due` not empty while `charges_enabled` is false | refused |
| `pending_verification` | nothing due, `requirements.pending_verification` not empty, `charges_enabled` false | refused |
| `active` | `charges_enabled` true | allowed |
| `action_needed` | `charges_enabled` true and `currently_due` not empty (Stripe gives `current_deadline`) | allowed, with a banner and a new onboarding link |
| `restricted` | `charges_enabled` false with `requirements.disabled_reason` or `past_due` | refused |
| `disconnected` | `account.application.deauthorized` received (the business removed Gocha in its dashboard) | refused |

- **The one rule:** a priced order or paid reservation is refused (`PAYMENTS_UNAVAILABLE`, 409) unless the status allows it. Free orders and free reservations are unaffected. The public business payload gains `acceptsPayments`.
- `payouts_enabled` false with `charges_enabled` true does not block sales; the owner sees a banner.
- If Stripe refuses the PaymentIntent because the account cannot charge, answer `PAYMENTS_UNAVAILABLE` and refresh the row.

## 2. Charge flow

### 2.1 Creating the payment

`POST /orders/{id}/payment` (the customer, order in `awaiting_payment`, total above 0):

1. If the order already has `payment_intent_id`, retrieve it and return its client secret.
2. Otherwise create the PaymentIntent with header `Stripe-Account: {acct}` and:
   - `amount` = `orders.total_minor`, `currency` = `orders.currency` (lowercase)
   - `application_fee_amount` = `orders.fee_minor` (left out when it is 0)
   - cards only at launch. Cards include Apple Pay and Google Pay. No bank debits or other delayed methods, so there is no long "processing" state
   - `metadata`: `order_id`, `business_listing_id`, `env`
   - automatic capture, no Stripe Customer, no saved cards
3. Call `CommerceService::attachPaymentIntent(orderId, intentId)` (3-10: one intent per order, a second call returns the first).
4. Answer `{clientSecret, publishableKey, stripeAccountId, amountMinor, currency, merchantDisplayName, merchantCountryCode}`. Nothing else leaves the server; no card data ever reaches it.

The statement descriptor and receipt branding are the business's own, because it is the merchant.

### 2.2 Idempotency keys

| Call | Key |
|---|---|
| Create connected account | `gocha:acct:{businessId}` |
| Create PaymentIntent | `gocha:order:{orderId}:pi` |
| Cancel PaymentIntent | none needed (cancelling twice is harmless) |
| Create refund | `gocha:refund:{orderRefundId}` (our row is inserted first) |
| Refund Gocha's fee separately | `gocha:feerefund:{orderRefundId}` |

Stripe keeps a key for at least 24 hours and rejects a reuse with different parameters. That is fine: order totals never change, and the payment window is 15 minutes. A retry after 24 hours is caught by step 1 above.

### 2.3 Fee calculation

Set once, in `CommerceService::createOrder` / `createReservation` at the lines marked `3-14 snapshots the fee here`:

```
fee_bps   = current admin fee in basis points (100 = 1%)
fee_minor = intdiv(total_minor * fee_bps + 5000, 10000)      # round half up
fee_minor = min(fee_minor, total_minor - 1)                   # Stripe: fee must be less than the amount
fee_minor = max(fee_minor, 0)
```

- Integers only. No floats anywhere.
- **Round half up to the nearest minor unit.** 12.49 at 1% is 0.12; 12.50 is 0.13; 0.50 is 0.01.
- Stripe requires the fee to be positive and less than the charge. A fee of 0 is sent as no fee.
- A fee change applies to new orders only. The order keeps its own `fee_bps` and `fee_minor` for life.
- The fee is taken on the whole order total (items, options, and later any delivery charge or tax if those are added).
- Admin limits: 0 to 1000 bps (0% to 10%), default 100. Every change is a new row in the fee history.

### 2.4 Zero-decimal and other currencies

Stripe takes amounts in the currency's smallest unit: `1099` is 10.99 USD, `500` is 500 JPY. The catalog already stores minor units with the decimals from `config/catalog.php`, so `total_minor` is sent as it is and the fee formula is the same for both.

- Zero-decimal on Stripe: BIF, CLP, DJF, GNF, JPY, KMF, KRW, MGA, PYG, RWF, VND, VUV, XAF, XOF, XPF.
- **Do not enable** without extra work: ISK and UGX (zero-decimal in life but sent to Stripe as two-decimal ending `00`), HUF and TWD (payouts in whole units only), and the three-decimal currencies (BHD, JOD, KWD, OMR, TND; the catalog already refuses them).
- 3-14 adds a test that every currency in `config/catalog.php` has a Stripe rule in `config/payments.php`. A currency without one cannot be used for paid orders.

### 2.5 Minimum charge

Stripe refuses charges below a minimum that depends on the business's settlement currency: 0.50 USD, 0.50 EUR, 0.30 GBP, 0.50 CAD, 0.50 AUD, 2.00 AED, 50 JPY, 0.50 SGD, 10 MXN (full list on Stripe's currencies page).

- `config/payments.php` holds `min_charge_minor` per enabled currency.
- An order with a total above 0 and below the minimum is refused at creation (`BELOW_MINIMUM`, 422). A total of 0 stays "nothing to pay" (3-10).
- At the US minimum (50 cents) the 1% fee rounds to 1 cent.

### 2.6 Expiry and late payment

- When an order is cancelled or expires, cancel its PaymentIntent.
- If the PaymentIntent is mid-payment at the deadline (`processing` or `requires_action`), push `expires_at` forward a few minutes instead of racing the expiry job (3-10, section 8).
- If money arrives after the order was cancelled or expired, `markOrderPaid` records it and sets the refund flag; the handler refunds it in full at once.

## 3. Webhooks

### 3.1 Two endpoints

With direct charges the payment, its refunds and its disputes live on the business's account. Their events go to an endpoint with the **Connected accounts** scope, and each event carries a top-level `account` (the `acct_` ID).

| Endpoint | Scope | Secret |
|---|---|---|
| `POST /api/webhooks/stripe/connect` | Connected accounts | `STRIPE_WEBHOOK_SECRET_CONNECT` |
| `POST /api/webhooks/stripe/platform` | Your account | `STRIPE_WEBHOOK_SECRET_PLATFORM` |

Both use the classic (snapshot) event format and are pinned to the same API version as the PHP SDK. Stripe now suggests "thin" events for new integrations; snapshot events remain supported and are what direct-charge events use, so we stay with one format.

A production Connect endpoint receives **test-mode events too**. Drop any event whose `livemode` does not match the server's mode (record it as `ignored`).

### 3.2 Events and what they call

| Purpose | Event (scope) | Action |
|---|---|---|
| Paid | `payment_intent.succeeded` (connect) | `markOrderPaid(orderId, intentId, amount_received, currency)`. Then, if `$order->needsRefund()`, refund in full. Write the ledger row |
| Failed | `payment_intent.payment_failed` (connect) | No status change. Store the decline code on the order's payment record. The customer may try again on the same intent until the order expires |
| Cancelled intent | `payment_intent.canceled` (connect) | Record only |
| Refund, full or partial | `charge.refunded`, `refund.created`, `refund.updated` (connect) | Upsert `order_refunds` from Stripe. Write ledger rows. When the charge is fully refunded **and** every refund is `succeeded`: `markOrderRefunded(orderId)`. A partial refund never changes the order status |
| Refund failed | `refund.failed` (connect) | Mark the refund failed, alert the business and admin. The order is not marked refunded |
| Dispute | `charge.dispute.created`, `.updated`, `.closed`, `.funds_withdrawn`, `.funds_reinstated` (connect) | Upsert `order_disputes`, write ledger rows for money moved, notify the business and admin. No order status change (3-10 has no disputed state) |
| Account | `account.updated` (connect) | Re-fetch the account, update `business_stripe_accounts` |
| Account removed | `account.application.deauthorized` (connect) | Mark `disconnected`, stop paid orders |
| Payouts | `payout.created`, `payout.updated`, `payout.paid`, `payout.failed`, `payout.canceled` (connect) | Upsert `stripe_payouts`. On `failed`, tell the owner to fix the bank account in Stripe |
| Gocha's fee | `application_fee.created`, `application_fee.refunded` (platform) | Confirm or correct `gocha_fee_minor` in the ledger |

`charge.refund.updated` is deprecated by Stripe; use `refund.updated`.

Only `markOrderPaid` and `markOrderRefunded` change an order from a webhook. No client call can.

### 3.3 Signature

- Verify with `\Stripe\Webhook::constructEvent(rawBody, Stripe-Signature header, secret)` on the **raw** request body, before reading any field. Tolerance 300 seconds (the SDK default). A bad signature answers 400 and stores nothing.
- One secret per endpoint and per mode. When a secret is rolled Stripe signs with both for up to 7 days; the SDK accepts either.
- The routes have no Sanctum auth and no user throttle. Stripe's published IP list can be added in nginx as a second layer.

### 3.4 Idempotent handling

1. Insert the event into `stripe_events` (`event_id` unique). If it is already there and `processed` (or `ignored`), answer 200. If another request holds a live claim on it, answer 409 so Stripe retries (section 15.2, item 3).
2. Process in a job. Today the queue is `sync` (1A-02 not finished), so the job runs inside the request; the code is the same once a worker exists.
3. On success mark `processed` and answer 200. On an exception mark `failed`, answer 500, and Stripe retries (live mode: up to three days, with backoff).
4. Each handler is safe to run twice on its own: `markOrderPaid` is repeatable, refunds and disputes are upserts keyed by the Stripe ID, ledger rows are unique on the balance transaction ID.

### 3.5 Out-of-order safety

Stripe does not promise event order and says not to order by `created`.

- For anything with changing state (account, refund, dispute, payout), the handler **fetches the object from Stripe** (with `Stripe-Account`) and stores what Stripe says now. An old event then cannot overwrite a newer state.
- `payment_intent.succeeded` is final, so its payload is used directly.
- Each handler first brings the order up to what the object proves. A refund event for an order still `awaiting_payment` fetches the PaymentIntent, runs the paid step, then the refund step.
- An event for an unknown order or account is stored as `ignored` and answered 200 (test accounts, other environments).
- The daily reconciliation (section 10) catches anything a lost event left behind.

## 4. Refunds

- A refund is created by the platform on the business's account: `POST /v1/refunds` with `Stripe-Account`, `payment_intent`, optional `amount`, `refund_application_fee`.
- The money comes from the **business's** Stripe balance. Stripe does not give back its own processing fee.
- If the business's balance is too low, a card refund waits as `pending` (up to 45 days, then fails). That is why an order is marked refunded only when the refund is `succeeded`.
- Triggers: `needsRefund()` true after a cancel, decline or late payment (full refund, automatic), and a new owner action for a partial or full refund (`POST /businesses/mine/{id}/orders/{order}/refunds`, `{amountMinor?, reason?}`). The sum of refunds can never exceed the amount paid; checked under the order lock.
- The business can also refund from its Stripe Dashboard. The webhook records it the same way.

**The Q9 rule.** Stripe does not return the platform's fee by default: "the connected account loses that amount". With `refund_application_fee=true` a full refund returns the whole fee and a partial refund returns a proportional part. With `false` Gocha keeps it.

Proposed admin setting, kept in the same history table as the fee: **"Return Gocha's fee on refunds"**, default **on**.

- Why on is the safe default: a business that gives the customer everything back should not also pay Gocha for a sale that did not happen. Gocha can lose at most its own 1%. Nobody else can be left short.
- The value is copied onto the order at creation (`fee_refundable`), like the fee, so a later change does not alter old orders.
- **True-up:** a refund made in the Stripe Dashboard cannot return Gocha's fee (only the platform can). When the setting is on and the webhook sees the fee refunded less than the proportional share, the handler refunds the difference through the application fee refund API. Tested.
- Disputes: Stripe never returns the application fee on a dispute. Default: Gocha keeps its fee on a lost dispute until the client says otherwise (section 12).

## 5. Disputes and negative balances

With the recommended account:

| | Who |
|---|---|
| Disputed amount | Taken from the business's Stripe balance |
| Dispute fee | The business (true whenever Stripe collects fees from the account) |
| Evidence | The business, in its Stripe Dashboard. Gocha can show a "Respond in Stripe" link |
| Business balance goes negative | Stripe offsets it against future sales and may debit the bank account |
| Business cannot pay | **Stripe** carries the loss. Gocha is not charged and holds no reserve |
| Gocha's 1% on the disputed sale | Stays with Gocha unless Gocha refunds it |

Gocha is still responsible for its own platform balance, which only ever goes down through fee refunds.

What Gocha records in `order_disputes`: Stripe dispute ID, order, charge, amount, currency, reason, status, evidence due date, funds withdrawn / reinstated times, closed time and outcome. The business and the admin are notified on creation and on close. The order keeps its fulfilment status; the business payload gains `dispute: {status, dueBy}`. A business with repeated disputes is an admin matter (suspend in 3-17), not an automatic rule.

## 6. Payouts

- Stripe pays the business's bank **automatically, daily** by default. How old a sale must be depends on the business's country: United States 2 business days; United Kingdom and most of the EU 7 calendar days at first, then 3 business days.
- The **first** payout of a new account is usually 7 to 14 days after its first live payment. The app should say so on the payments screen, as Stripe's timing, not Gocha's.
- The business changes its bank account and schedule itself in the Stripe Dashboard. Gocha does not set schedules (that would need Stripe's "platform controls") and never touches a business's bank details.
- What the business sees in Gocha: status, available and pending balance (`GET /v1/balance` with `Stripe-Account`, read live, not stored), the list of payouts from `stripe_payouts` (amount, status, expected arrival), and a button to open the Stripe Dashboard. A failed payout shows a clear message to fix the bank account in Stripe.
- Gocha's fees collect in Gocha's own Stripe balance and are paid to Gocha's bank on Gocha's schedule.

## 7. Countries and currencies (Q13)

- Stripe accounts (and so full-dashboard connected accounts) exist only where Stripe operates. Listed on stripe.com/global on 2026-12-11: Australia, Austria, Belgium, Brazil, Bulgaria, Canada, Croatia, Cyprus, Czech Republic, Denmark, Estonia, Finland, France, Germany, Gibraltar, Greece, Hong Kong, Hungary, Ireland, Italy, Japan, Latvia, Liechtenstein, Lithuania, Luxembourg, Malaysia, Malta, Mexico, Netherlands, New Zealand, Norway, Poland, Portugal, Romania, Singapore, Slovakia, Slovenia, Spain, Sweden, Switzerland, Thailand, United Arab Emirates, United Kingdom, United States. Marked "extended network": Côte d'Ivoire, Ghana, Kenya, Nigeria, South Africa. Marked "preview": India, Indonesia.
- A business in a country not on the list **cannot take payments through Gocha**. Gocha cannot change that.
- A direct charge settles in the business's country and currency. Gocha's fee is converted to Gocha's own currency when they differ. A platform outside Brazil cannot collect fees from Brazilian accounts.

**Recommendation: launch with one country and one currency, the country where Gocha's own Stripe account is registered and its home currency.** Then nothing is converted, one minimum applies, and one set of terms covers everyone. Until Q13 is answered the build assumes the United States and USD, as a config value.

Enforced in 3-14: a business can start Stripe onboarding only if its country is in `payments.countries`, and paid orders need the catalog currency to equal the connected account's default currency.

To add a country later:

1. Stripe supports it, and allows Gocha's platform to connect accounts there (check in Connect settings; section 14, item 4).
2. Its currency is in `config/catalog.php` and `config/payments.php` with decimals and minimum charge.
3. Payout timing text for that country.
4. Merchant terms and refund policy checked for that country (client's lawyer). Europe and the UK also bring card authentication (3-D Secure), which the Stripe sheets handle.
5. A test-mode business in that country goes through onboarding, pay, refund and dispute.

## 8. Apple Pay and Google Pay

Gocha sells physical goods and real-world services through businesses, so Apple's rules allow Apple Pay and cards instead of in-app purchase. A business selling digital content inside the iOS app would break that; the merchant terms should forbid it.

**iOS app (Apple Pay).**

1. In the client's Apple Developer account: create a Merchant ID (for example `merchant.ai.gocha.app`).
2. In Gocha's Stripe Dashboard (iOS certificate settings): download Stripe's certificate request, use it in the Apple account to create the Apple Pay Payment Processing Certificate, and upload the certificate to Stripe. Only Stripe's request file works.
3. Add the Apple Pay capability with that Merchant ID to the app ID, then regenerate the provisioning profiles.
4. In the app: `merchantIdentifier` on Stripe's provider and `merchantCountryCode` on the sheet.
5. Per business: the docs name no extra step for native apps with direct charges, and do not say so outright either (section 14, item 2).

**Web (Apple Pay and Google Pay in Stripe's web element).**

- No Merchant ID and no certificate. Stripe handles Apple's merchant validation.
- The domain must be registered as a **payment method domain**. With direct charges it must be registered **on every connected account**: `POST /v1/payment_method_domains` with `Stripe-Account` and `domain_name=app.gocha.ai`. 3-14 does this when an account first becomes able to charge and stores `payment_domain_registered_at`. Register it on the platform too, and again in the test sandbox.

**Android app (Google Pay).** Add the wallet meta-data line to the manifest, enable Google Pay in the sheet, then request production access in the Google Pay & Wallet Console (integration type "Gateway", with screenshots). Google's review time is Google's. No per-business step is documented.

## 9. App SDK check for 3-15

App today: React Native 0.87.0, React 19.2.3, New Architecture on, Android `minSdk` 24 / `compileSdk` 37 / Kotlin 2.2.0, iOS 15.1.

**Native: `@stripe/stripe-react-native`.**

- Latest is 0.87.0 (2026-12-09). The number matching React Native's is a coincidence.
- 0.86.0 (2026-12-02) raised the minimum to **React Native 0.87**, and the README says the **New Architecture is required**. React is accepted at any version. Android needs `minSdk` 24, `compileSdk` 37, Kotlin 2.x. iOS needs 15 or later. The app meets every one.
- For direct charges the SDK takes the business's account as `stripeAccountId`. It changes per business, so call `initStripe` with it before each sheet.
- 3-D Secure needs a return URL scheme registered in the app (`urlScheme`) and the iOS app delegate forwarding that URL to the SDK.

**Verdict: supported on paper, with one real risk on iOS.** Since 0.78 (mandatory since 0.84) the SDK pulls Stripe's iOS code through Swift Package Manager and **requires dynamic frameworks** (`use_frameworks! :linkage => :dynamic` in the Podfile). Our Podfile builds static libraries today and carries LiveKit WebRTC and Nitro modules. Whether all pods build as dynamic frameworks was not tested here (no simulator, no build). The release that supports RN 0.87 is also nine days old.

3-15 therefore starts with a build-only task, one day at most: add the SDK pinned to an exact version, switch iOS to dynamic frameworks, build iOS and Android, place a call and record a voice note to prove nothing else broke. Only then build the sheet.

**Web: Stripe.js Payment Element.** `@stripe/stripe-js` 10.5.0 with `@stripe/react-stripe-js` 8.0.0 (accepts React 16.8 up to below 20, so React 19 is fine). In a `.web` twin: `loadStripe(publishableKey, {stripeAccount})`, one Stripe instance per business, `<Elements>` with the client secret, `<PaymentElement>`, `stripe.confirmPayment` with a `return_url` on `app.gocha.ai`. Stripe.js must load from `js.stripe.com`; it cannot be bundled. No compatibility risk.

**Fallback if the native build fails: Stripe-hosted Checkout in the browser.** The server creates a Checkout Session on the business's account (`Stripe-Account` header, `payment_intent_data[application_fee_amount]`, `payment_intent_data[metadata][order_id]`, success and cancel URLs on `app.gocha.ai` that return to the app) and the app opens it in the system browser tab.

- Apple Pay and Google Pay work on hosted Checkout with no certificate and no domain registration.
- The same direct charge, the same fee, the same webhooks. It ends in a PaymentIntent, so sections 3 to 10 stand.
- Two differences for 3-14: the PaymentIntent may not exist until the customer pays, so `attachPaymentIntent` is called from `checkout.session.completed` or `payment_intent.succeeded`; and the session's own expiry is set to the order's.
- Cost: the customer leaves the app for a moment. It is a brief break from "one card, one sheet", not a loss of function.
- Payment Links do not fit: they are fixed-price links, not one payment per order.

3-14 should keep "create the thing the client pays with" behind one method so either route can be served.

## 10. Ledger and reconciliation

**`payment_ledger`**, insert only. One row per Stripe balance transaction on the business's account. Amounts are signed minor units in the order currency.

| Column | Meaning |
|---|---|
| `order_id`, `business_listing_id`, `stripe_account_id` | whose money |
| `entry_type` | `charge`, `refund`, `fee_refund`, `dispute`, `dispute_reversal`, `adjustment` |
| `currency` | ISO code |
| `gross_minor` | balance transaction `amount` |
| `gocha_fee_minor` | the `application_fee` line of `fee_details` |
| `stripe_fee_minor` | the `stripe_fee` lines of `fee_details`, **as Stripe reports them**. Never computed by us. NULL until known |
| `net_minor` | balance transaction `net` (what the business keeps) |
| `stripe_balance_transaction_id` | unique |
| `stripe_object_id` | `ch_`, `re_`, `dp_` or `fr_` ID |
| `occurred_at`, `reconciled_at` | Stripe's time; when the daily job confirmed it |

For one order, `sum(gross) - sum(gocha_fee) - sum(stripe_fee) = sum(net)`.

**Objects read** (all on the business's account, with `Stripe-Account`, unless marked):

- PaymentIntent, expanded to `latest_charge.balance_transaction`: gross, fees, net for the sale. The application fee is created a moment after the charge, so the fee line may be filled by the `application_fee.created` event or the daily job.
- Refund → its `balance_transaction`.
- Dispute → its `balance_transactions` (withdrawal, reinstatement, dispute fee).
- Balance transactions list (`type`, `amount`, `fee`, `fee_details`, `net`, `source`, `created`).
- Payouts, for the payouts list only. Payouts are not ledger rows.
- On the platform: Application Fees (`amount`, `amount_refunded`, `charge`, `account`).

**Daily job** `gocha:payments-reconcile` (scheduled; covers the previous three UTC days so late items are picked up):

1. For each connected account with activity, list its balance transactions for the window.
2. Every transaction that belongs to an order must have a ledger row with the same amounts. A missing row is **added from Stripe** (Stripe is the truth). A different amount is an issue.
3. Every ledger row must exist at Stripe.
4. Every order in a paid state has a succeeded charge of exactly `total_minor`; every succeeded PaymentIntent carrying an `order_id` belongs to an order that is paid, or refunded, or flagged for refund.
5. Every order where `needsRefund()` is true has a refund, or one is created.
6. Platform side: the sum of application fees and their refunds equals the ledger's `gocha_fee_minor` for the window; the fee true-up of section 4 is applied.
7. Issues go to `payment_reconciliation_issues` and the admin. The job never changes an order's status and never moves money except steps 5 and 6.

The PLAN's acceptance test stands: after the test-mode run the ledger equals Stripe to the cent.

## 11. What 3-14 builds, in order

1. **Config** `config/payments.php`: `enabled` (`GOCHA_PAYMENTS_ENABLED`, default false), pinned Stripe API version, `default_fee_bps` 100, `max_fee_bps` 1000, `countries`, per-currency `min_charge_minor` and Stripe rule, webhook tolerance, return URLs. `stripe/stripe-php` pinned.
2. **Infisical secret names** (one set per environment, test keys outside production): `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY`, `STRIPE_WEBHOOK_SECRET_CONNECT`, `STRIPE_WEBHOOK_SECRET_PLATFORM`. Not secret, plain config: `APPLE_PAY_MERCHANT_ID`.
3. **`StripeGateway` interface** with a real and a fake implementation. Every Stripe call goes through it. Tests never touch the network.
4. **Tables**
   - `business_stripe_accounts`: business (unique), `stripe_account_id` (unique), country, default currency, `charges_enabled`, `payouts_enabled`, `details_submitted`, requirements (JSON), `disabled_reason`, `current_deadline`, `livemode`, `payment_domain_registered_at`, `disconnected_at`, `synced_at`
   - `platform_fee_settings` (history): `fee_bps`, `refund_returns_fee`, `changed_by`, `effective_at`. The newest row is current. Changed only on the 3-17 web admin page (`/admin/fees`)
   - `orders`: add `fee_refundable`, `stripe_account_id`, `charge_id`, `last_payment_error`. `fee_bps`, `fee_minor`, `payment_intent_id` exist
   - `order_refunds`, `order_disputes`, `stripe_payouts`, `stripe_events`, `payment_ledger`, `payment_reconciliation_issues` (sections 3, 4, 5, 10)
5. **Fee snapshot** in `CommerceService` (section 2.3), and the gates `PAYMENTS_UNAVAILABLE` and `BELOW_MINIMUM` at creation.
6. **Onboarding**: `POST /businesses/mine/{id}/payments/onboarding-link`, `GET /businesses/mine/{id}/payments` (status, requirements, balance, dashboard link), the `return` and `refresh` web routes, account sync.
7. **Payment**: `POST /orders/{id}/payment` (section 2.1), PaymentIntent cancel on expiry and cancel, the extend-on-processing rule.
8. **Webhook handler**: both endpoints, signature, `stripe_events`, the table in 3.2. Realtime and push for the order card are sent from `moveOrder` (3-11), not from here.
9. **Refunds**: automatic refund when `needsRefund()`, the owner refund endpoint, Q9 setting, fee true-up.
10. **Payouts and disputes**: records, owner payload, `GET /businesses/mine/{id}/payments/payouts`.
11. **Ledger and daily reconciliation** command, scheduled.
12. **Loose ends from 3-10**: deleting a business or an account is never refused (store rules); 3-10 already cancels its open orders as the system and requests refunds (orders.md section 9), so 3-14 only refunds what `needsRefund()` shows; Stripe records are kept on account deletion, as the law requires; `gocha:orders-dev-pay` stays local-only.
13. **Docs**: update `PROJECT_KNOWLEDGE.md`, a go-live checklist in `docs/ops/`.

**Tests that matter** (server rules only, no UI tests):

- Fee: a table of totals and basis points including halves, the 0 fee, the clamp, a zero-decimal currency.
- Payment creation: same intent on a second call, refused when the business cannot charge, refused below the minimum, the right `Stripe-Account` and fee sent.
- Webhook: bad signature is 400 and stores nothing; wrong `livemode` ignored; the same event twice has one effect; refund event before the paid event; stale `account.updated`; amount or intent mismatch is refused; unknown order ignored.
- Late payment on a cancelled or expired order is refunded in full.
- Partial refund keeps the status and writes the ledger; full refund marks refunded only on `succeeded`; refunds can never exceed the payment (two at once, on MariaDB).
- Q9 on and off; the fee true-up after a dashboard refund.
- Dispute recorded, order status untouched. Deauthorised account stops paid orders.
- Reconciliation: finds a missing row, a wrong amount, and an order paid at Stripe but not in Gocha.
- Then the manual test-mode run from PLAN section 4 on iOS, Android and web.

Because this touches money, it gets the separate review pass the PLAN requires before merge.

## 12. What the client must provide

| Item | Detail |
|---|---|
| Stripe account | Opened in Gocha's legal name (decision 10), business verified, bank account added, two-step sign-in on. The country chosen here decides the launch country and currency |
| Platform profile | Connect switched on and Stripe's platform questionnaire completed: businesses sell directly to customers, direct charges, Stripe-hosted onboarding, full Stripe Dashboard, Stripe carries losses. If Stripe asks, enable Accounts v1 support only on our request |
| Connect settings | Platform name, icon and brand colour (`#1B00D8`), support email and URL, the return domain `app.gocha.ai`. Stripe-hosted onboarding requires them |
| Keys | A developer seat on the Stripe account for us, or restricted keys placed in Infisical by the client. Test mode first. Never sent by chat or email |
| Apple Pay | Apple Developer access to create the Merchant ID and the processing certificate, and to add the capability to the app ID (section 8) |
| Google Pay | Access to the Google Pay & Wallet Console tied to the Play account, to request production access |
| Terms | Merchant terms for businesses (the fee, who pays Stripe, refunds, disputes, banned goods, no digital goods on iOS), a customer-facing refund policy, and wording that the business, not Gocha, is the seller. Client's lawyer |
| Answers | The questions below |

Not in Gocha's or our hands, so not promised: Stripe approving Gocha's platform, Stripe's identity checks and their timing for each business, payout timing, dispute rulings, Apple's and Google's review of the wallet setup.

**Open questions and the default we build if there is no answer**

| # | Question | Default |
|---|---|---|
| Q9 | Is Gocha's 1% returned when an order is refunded? | Yes, in proportion. Admin setting, default on |
| Q9b | And when a business loses a dispute? | No, Gocha keeps it. Can be refunded by hand |
| Q12 | Are reservations paid in full, by deposit, or free? | Free or paid in full (both built in 3-10). Deposits not built. The fee applies only to paid amounts |
| Q13 | Launch country and currency | The country of Gocha's Stripe account; assumed United States and USD in config |
| Q15 (new) | Payment methods at launch | Cards, Apple Pay, Google Pay only. No bank debits or pay-later |
| Q16 (new) | May a business refund from its Stripe Dashboard as well as in Gocha? | Yes. It cannot be prevented with a full dashboard; Gocha records it |
| Q17 (new) | Receipts | The order card in chat is the receipt. No Stripe email receipt at launch |
| Q18 (new) | Is the fee taken on the whole order, including any future delivery charge or tax? | Yes, on the whole total |

## 13. Sources

Stripe documentation, read 2026-12-11:

- Account properties and types: https://docs.stripe.com/connect/migrate-to-controller-properties , https://docs.stripe.com/connect/accounts (types marked legacy) , https://docs.stripe.com/connect/accounts-v2 , https://docs.stripe.com/connect/accounts-v2/connected-account-configuration , https://docs.stripe.com/connect/accounts-v2/account-creation , https://docs.stripe.com/connect/integration-recommendations
- Fees: https://docs.stripe.com/connect/direct-charges-fee-payer-behavior
- Direct charges, application fee, refunds: https://docs.stripe.com/connect/direct-charges (React Native, web element and hosted variants) , https://docs.stripe.com/refunds
- Onboarding and requirements: https://docs.stripe.com/connect/hosted-onboarding , https://docs.stripe.com/connect/handling-api-verification
- Webhooks: https://docs.stripe.com/connect/webhooks , https://docs.stripe.com/webhooks , https://docs.stripe.com/api/events/types
- Idempotency: https://docs.stripe.com/api/idempotent_requests
- Currencies and minimums: https://docs.stripe.com/currencies , https://docs.stripe.com/connect/currencies
- Disputes and risk: https://docs.stripe.com/connect/disputes , https://docs.stripe.com/connect/risk-management , https://docs.stripe.com/connect/account-balances
- Payouts: https://docs.stripe.com/connect/manage-connected-account-payouts , https://docs.stripe.com/connect/manage-payout-schedule , https://docs.stripe.com/payouts , https://docs.stripe.com/connect/platform-controls-for-stripe-dashboard-accounts
- Countries: https://stripe.com/global , https://docs.stripe.com/connect/cross-border-payouts
- Wallets: https://docs.stripe.com/apple-pay , https://docs.stripe.com/google-pay , https://docs.stripe.com/payments/payment-methods/pmd-registration , https://docs.stripe.com/elements/express-checkout-element
- Ledger objects: https://docs.stripe.com/api/balance_transactions/object , https://docs.stripe.com/api/application_fees/object , https://docs.stripe.com/reports/balance-transaction-types
- SDKs: https://github.com/stripe/stripe-react-native/releases (0.78.0, 0.84.0, 0.86.0, 0.87.0) and its README; npm `@stripe/stripe-react-native` 0.87.0, `@stripe/react-stripe-js` 8.0.0, `@stripe/stripe-js` 10.5.0; `stripe/stripe-php` 23.1.0

**Changed recently, and easy to get wrong from older guides**

- Standard, Express and Custom are legacy names. New platforms are steered to Accounts v2, and creating accounts through v1 may need to be enabled.
- Stripe suggests thin events and "event destinations" for new webhooks. Snapshot events still work and are what we use.
- `charge.refund.updated` is deprecated in favour of `refund.updated`.
- `@stripe/stripe-react-native`: minimum React Native 0.87 and New Architecture only (0.86.0, 2026-12-02); iOS through Swift Package Manager with dynamic frameworks, the CocoaPods route removed (0.84.0, 2026-10-27).
- The direct-charge examples now show `allowed_payment_method_types`; older guides use `payment_method_types`. Use whichever the pinned API version accepts.

## 14. Not confirmed

1. **Accounts v2 in practice.** The docs call v2 "broadly available to Connect platforms" and the stable PHP SDK has it, but every v2 example in the docs sends a `.preview` version header, and no API call was made here. Also to prove in test mode: that a v2-created account reports `charges_enabled` and sends `account.updated` through v1 as the docs say. Fallback in 1.2.
2. **Apple Pay in the native app, per business.** The docs describe the platform's Merchant ID and certificate and name no per-account step for native apps with direct charges, but never state it. Prove with a test-mode Apple Pay payment on a connected account before promising Apple Pay at launch.
3. **Zero-decimal list.** Stripe's page builds that list in the browser and it did not come through in the text we fetched. The list in 2.4 is the long-standing one; check it against the live page when a zero-decimal currency is first enabled.
4. **Cross-country connecting.** Whether Gocha's platform, from its home country, may connect businesses in each other Stripe country was not found stated in one place. Only the Brazil limit was. It does not matter for a one-country launch.
5. **Stripe's prices.** Not quoted on purpose. The docs say no Connect fee applies when Stripe collects fees from the connected account; the client should confirm on Stripe's pricing page for their country.
6. **iOS build with dynamic frameworks.** Not attempted (section 9).
7. **Automatic bank debits for a negative balance** are described as off by default "for most connected accounts"; the exact default for our configuration was not confirmed. It affects only the business and Stripe.
8. **The launch country.** Nothing in the repo says where Gocha's company is registered. United States and USD is an assumption (Q13).

## 15. As built (3-14)

The server side of sections 1 to 8, 10 and 11 is built on `feature/3-14-stripe`. No Stripe account or key existed: **no Stripe API call has ever been made by this code**. Every test runs offline against `tests/Support/FakeStripeGateway` or, for the SDK adapter, a mocked HTTP client. Section 15.3 lists what the first test-mode run must prove.

### 15.1 Where things are

| Piece | Where |
|---|---|
| Config, kill switch | `config/payments.php`. The switch is the one 3-11 added: `orders.payments_enabled` (`GOCHA_PAYMENTS_ENABLED`, default false), `payments.enabled` in `GET /api/meta`, read through `Payments::enabled()` |
| Every Stripe call | `Services/Payments/StripeGateway` (interface) → `StripeSdkGateway` (`stripe/stripe-php` ^23.1, API version pinned in config). Nothing else imports the SDK, except `Webhook::constructEvent` in `StripeWebhookService` |
| Account create + link (v2 or v1) | `StripeAccountCreator`, the one class that changes if Accounts v2 does not behave as documented. `STRIPE_ACCOUNT_API=v2` (default) or `v1` (controller properties). Reads are always v1 |
| Onboarding, status, payouts | `PaymentAccountService`, `PaymentAccountController`. Owner only (`BusinessListingPolicy::managePayments`) |
| Fee | `Support/PlatformFee::forTotal`, `PlatformFeeSettings` (history table; newest row is current), `PaymentTerms` (the snapshot and the gate, called inside `CommerceService`'s create transaction) |
| PaymentIntent | `OrderPaymentService::start`, `POST /api/orders/{order}/payment` |
| Webhooks | `StripeWebhookService::receive`, `POST /api/webhooks/stripe/connect` and `/platform` |
| Refunds | `RefundService`, job `Jobs/Payments/RefundOrder`, `POST /api/businesses/mine/{id}/orders/{order}/refunds` |
| Ledger, reconciliation | `LedgerService`, `ReconciliationService`, `gocha:payments-reconcile` (daily 03:20, `--days=` to widen) |
| Event replay | `StripeWebhookService::replayDue`, `gocha:payments-events-replay` (every 5 minutes) |
| Paid step | `PaidStep::apply`: the webhook, any event that proves a payment, and expiry at the cap |
| Admin fee | Web admin only: `GET|POST /admin/fees` (3-17, `FeeController`, 2FA, audit row `fees.changed`), through `PlatformFeeSettings::change`. 3-14's `GET|PUT /api/admin/payments/fee` (`is_admin` only, no 2FA, no audit) was removed in the 3-17 review; the app never called it |

### 15.2 Decisions made while building

1. **Refund idempotency key is `gocha:order:{id}:refund:{n}`**, where `n` is `order_refunds.seq` (unique per order). The row is written, under the order lock, before Stripe is called, so a retry of the same refund sends the same key and a second refund of the same order gets the next `n`. Refund rows are read with a locking read under the order lock: two refunds at once cannot exceed the payment (proven with concurrent processes on MySQL/MariaDB, `CommerceConcurrencyTest`).
   - **A refund Stripe did not answer** (network, rate limit, 5xx) stays `created`, still holding its amount. The owner's call answers **202** with the refund `created` (pending). It is never marked failed for that, so its amount is never freed while Stripe may have made it.
   - **An owner tapping again** while their refund is unanswered gets that same row, sent again with the same key: a retap cannot make a second refund. A tap for a different amount meanwhile is 409 `REFUND_PENDING`.
   - **The sweep** (`gocha:orders-expire`, every minute) resends every unanswered `created` row older than a minute, owner's and automatic, with its own key. That also covers a row orphaned between the insert and the Stripe call. Stripe keeps a key for 24 hours only, so a row older than an hour is first looked up among the payment's refunds at Stripe (by `gocha_refund_seq` metadata) and linked if Stripe made it.
   - Only a definitive refusal from Stripe marks the row `failed` and frees its amount (`REFUND_REFUSED`).
2. **Fee true-up key is `gocha:order:{id}:feerefund:{target}`**, `target` being the total fee that should have gone back by then. Used when a refund did not return Gocha's fee (a Dashboard refund) and the order's Q9 copy says it should. The whole step (read the succeeded refunds, read the fee's `amount_refunded`, create the fee refund) runs **under the order lock** (orders.md section 5, step 4), so two refund events settling at once cannot both send their difference from the same stale `amount_refunded` (proven with concurrent processes, `CommerceConcurrencyTest`).
3. **Events are handled in the request, not on a queue.** The event row is stored (id, type, account, object id, livemode; **no payload**) and claimed with an atomic update before handling.
   - A handler that throws marks the event `failed` and answers 500, so Stripe redelivers.
   - A redelivery of a finished (`processed` or `ignored`) event answers 200 `duplicate`. A delivery that arrives **while another request holds a live claim** answers **409** `WEBHOOK_IN_PROGRESS`, never 200: if that handler dies, Stripe still has the event to send again.
   - A claim older than 5 minutes is a dead handler and is taken over. Each claim writes a random `claim_token`; the final status update has `WHERE claim_token = ?`, so only the current holder can finish an event. A handler that loses its claim logs `gocha.payments.webhook_claim_lost` and writes nothing (its work is idempotent).
   - **Replay.** `gocha:payments-events-replay`, every 5 minutes, runs `failed` events, stale `processing` claims and events stored but never claimed through the same handlers. Each waits 5, 10, 20, ... minutes (at most 6 hours) after its last attempt. After `payments.webhooks.replay_max_attempts` (8) attempts, Stripe deliveries included, the event is marked `outcome = replay_exhausted` and logged once with the ops alert `STRIPE_WEBHOOK_REPLAY_EXHAUSTED`. A later Stripe redelivery can still finish it.
4. **Nothing in an event body is trusted beyond ids.** The handler re-fetches the PaymentIntent, refund, dispute, account, payout or application fee from Stripe and acts on that. An order is found only by its stored `payment_intent_id` and account, never by metadata.
5. **Late payment** (the order was cancelled or expired first): `markOrderPaid` records it and requests a refund (3-10), and the refund job returns it in full. An amount or currency that differs from the order is refused, logged as a reconciliation issue (`payment_refused`), and never marks the order paid.
6. **Only a refund Stripe reports as `succeeded` counts.** `RefundService::settle` sums succeeded refunds; the order moves to `refunded` when they cover the total. `pending`, `requires_action`, `failed` and `canceled` change nothing but hold (or release) the refundable amount.
7. **Expiry asks first.** `gocha:orders-expire` cancels the intent before expiring an order; if the payment is `processing`, needs action or has `succeeded` (its webhook is on the way), the window is extended by `extend_minutes` (5). Every extension stops at the cap: the payment window plus `max_extension_minutes` (30), counted from the intent's creation. A `succeeded` intent still unpaid at the cap means its webhook was lost or keeps failing: expiry runs the paid step itself (`PaidStep`, the same code the webhook and the replay use) from the intent it just read, instead of extending forever.
8. **Kill switch.** Off: onboarding and payment-start routes answer 404, orders are created exactly as before 3-14 (no fee, no gate, nothing can be paid). Webhooks, refunds and reconciliation keep working whenever a key is set, so money taken before a switch-off is still followed and returned. `GOCHA_PAYMENTS_REFUNDS_PAUSED=true` stops automatic refunds only (for an incident); the sweep in `gocha:orders-expire` picks them up when it is cleared.
9. **Fee snapshot only when payments are on.** Orders created while the switch is off keep `fee_bps` NULL and cannot be paid later; a draft submitted after the switch came on gets its terms at submit.
10. **Reservations follow the order rule.** A business cancelling a confirmed, paid reservation must refund it: `refund: false` is refused with 422 `REFUND_REQUIRED` (this changes orders.md section 10).
11. **Reconciliation also repairs.** Besides reporting, the daily run settles a refund whose webhook was lost (it is in the balance transactions) and writes the missing ledger rows. Mismatches are stored in `payment_reconciliation_issues` (one row per fingerprint) and logged by id and code only.
12. **Logging** is ids, statuses and Stripe error codes. No secret, client secret, event body or card data is logged or stored.
13. **Disputes**: recorded in `order_disputes`. Only a lost dispute changes the order (`markOrderRefunded` with `dispute_lost`). Q9b (fee kept on a lost dispute) is the Stripe default and nothing is done about it.
14. **The card's Pay button (3-11)** is enabled only when the switch is on and the order carries its payment terms (`stripe_account_id`); an order made while payments were off cannot be paid.
15. The v2 Account Link is created without a `configurations` list, as the SDK's types allow; confirm in test mode (15.3).
16. **Only `account_invalid` means the business disconnected.** `StripeGatewayException::accessRevoked()` is true for that code only (Stripe: "does not have access to account ... Application access may have been revoked"). A 401, `platform_api_key_expired` or any other 403 is **our** key or permissions (`platformAuthFailed()`): the webhook throws (500, Stripe redelivers, the replay retries), `PaymentAccountService::sync` throws, nothing is marked disconnected and no new account is created. Each is logged with the ops alert `STRIPE_PLATFORM_AUTH_FAILED` (where, ids and the Stripe code; no key).
17. **The onboarding refresh URL is single use.** It makes a new onboarding link without a session, so it carries a nonce: valid 15 minutes (`payments.onboarding.refresh_valid_minutes`), used up on the first load, and only for the newest link (each new link replaces it). Only its SHA-256 is stored (`business_stripe_accounts.onboarding_refresh_hash`). Used, replaced or expired it answers 410 and the owner starts again from the app. The return URL stays signed for 24 hours: it only re-reads the account and sends the owner to the app.

### 15.3 To prove with a Stripe test account before go-live

None of this could be checked without an account. `docs/ops/payments-go-live.md` has the steps.

1. Accounts v2 create and account link: the request shape Stripe accepts, and that the account is readable through v1 with `charges_enabled`, `payouts_enabled` and `requirements`. If not, set `STRIPE_ACCOUNT_API=v1`.
2. `account.updated` is delivered to the connect endpoint for a v2-created account.
3. The error code Stripe returns for a deauthorised account: `accessRevoked()` assumes `account_invalid` only. Also check that an expired or rolled key gives 401 (`platformAuthFailed()`), and `account.application.deauthorized` delivery.
4. `refund_application_fee: true` on a partial refund: the rounding of the proportional fee, and when `amount_refunded` on the application fee changes. The true-up assumes Stripe's own proportional amount.
5. Balance transaction types and `fee_details` for a charge, a refund, a fee refund, a dispute and a payout on a connected account (`Support/LedgerEntryType::fromBalanceTransaction`).
6. Payment methods: the intent is created with `payment_method_types: ['card']` (cards, which includes Apple Pay and Google Pay wallets). Confirm that is what the sheet needs, or move to automatic payment methods once Q15 is answered.
7. Payment method domain registration for web, and Apple Pay (section 14 item 2).
8. That each webhook endpoint is created with the pinned API version, and the event list of section 3.2.

### 15.4 Not built in 3-14

- Notices to the business or an admin when a refund keeps failing, a dispute opens or a payout fails. They are stored and logged; 3-11 / 3-17 show them.
- Dispute details in the customer and owner order payloads.
- The admin pages (3-17) and the payment sheet (3-15).
- Only USD and the United States are enabled; other currencies have a rule in config but no minimum, so they are refused until someone sets one.

## 16. As built (3-15, web part)

The web payment sheet and the owner's payments screen are built. The native sheet is not: `@stripe/stripe-react-native` needs the build-only check of section 9 (iOS dynamic frameworks), and that waits on the owner's approval. No Stripe account or key existed, so nothing here has talked to Stripe; the screenshots used a stubbed Stripe.js and mocked payment routes.

| Piece | Where |
|---|---|
| The hook | `mobile/gocha-app/src/commerce/payment.ts` (native: always `unavailable`, nothing opens) and `payment.web.ts` (web: start the payment, open the sheet) |
| Rules (tested) | `src/commerce/paymentFlow.ts`: start answer check, refusal → message, Stripe confirm result → close or stay, Stripe locale, return URL |
| Sheet | `src/components/commerce/PaymentSheetHost.web.tsx` (one per app, lazy) → `StripePaymentSheet.web.tsx` (`loadStripe(pk, {stripeAccount})`, `Elements` + `PaymentElement` in our `Sheet`) |
| Redirect return | `src/commerce/paymentReturn.ts`, `src/components/commerce/PaymentReturnRouter.tsx`, called first in `web/main.tsx` |
| Owner screen | `src/screens/businesses/BusinessPaymentsScreen.tsx`, `src/business/paymentAccount.ts`, `src/business/openStripePage(.web).ts` |

Decisions:

1. **One sheet host, reached through a small bus.** `startOrderPayment` stays a plain function (the 3-11 contract); the sheet lives once in the app shell, inside the theme, language and direction providers, so it matches the app in light, dark and RTL. Only `.web.tsx` files import `@stripe/*`; the Stripe code is a lazy chunk and Stripe.js itself loads from js.stripe.com only when a customer taps Pay (`@stripe/stripe-js/pure`).
2. **Direct charge on the web:** `loadStripe(publishableKey, {stripeAccount: stripeAccountId})`, one instance per business account, `Elements` with the order's client secret. Appearance follows our palette; the Element's locale is the app language when Stripe speaks it, else `auto`.
3. **Outcomes.** `submitted` only when `confirmPayment` reports the intent `succeeded`, `processing` or `requires_capture` (or Stripe says it was already confirmed). Card and form errors keep the sheet open with Stripe's own localized text; other errors keep it open with ours. A confirm in flight cannot be closed. Start refusals come back as `failed` with a translated message under the card (`PAYMENTS_UNAVAILABLE`, `PAYMENT_WINDOW_PASSED`, `INVALID_TRANSITION`, `BELOW_MINIMUM`, `PAYMENT_PROVIDER_ERROR`, rate limit); a 404 (switch off) is `unavailable`. **Nothing on the client marks an order paid**: the card becomes the receipt when the webhook has moved the order.
4. **3-D Secure.** `redirect: 'if_required'`: cards check in Stripe's own frame and stay on the page. A redirect method returns to `/?account={user}&conversation={chat}&payment=return&order={id}`, so the 1A-10 chat link opens the chat; Stripe's `payment_intent`, `payment_intent_client_secret` and `redirect_status` are removed from the address before anything else runs.
5. **Owner screen** (same on web, iOS and Android): status from `GET .../payments`, setup with `POST .../payments/account` (first time, or after a disconnect) then `POST .../payments/onboarding-link`, opened in the system browser (web: same tab, because the link arrives after a server call and a new tab would be a blocked pop-up; Stripe's return route brings the owner back to the screen). Back in the app (`AppState` active after a setup tap, or the web return page) it asks `GET .../payments?refresh=1`. Stripe requirement codes are shown as a few plain hints; a `rejected.*` account gets no setup button (more details cannot fix it). Hidden while `payments.enabled` is false.
6. No backend change was needed.

Still to do: the native sheet after the build check (section 9; fallback is hosted Checkout), a test-mode run on web with a real test key (Payment Element, a 3-D Secure test card, the redirect return, wallets once the payment method domain is registered), then iOS and Android.
