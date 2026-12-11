# Privacy policy and terms: what Phase 3 adds (input for the owner and lawyer)

**This is not legal text.** The privacy policy (https://gocha.ai/privacy) and the terms
(https://gocha.ai/terms) live on the marketing site, which is a separate host and not in
this repository; there are no in-repo drafts to edit. This file lists the facts of the
`phase/3` build that those pages must cover, and the points only the client and the
client's lawyer can decide. Checked against `origin/phase/3` at `73a8c8e` on 2026-12-12
(3-17 admin pages merged as #107; **(3-17)** marks what they added).

Markers used below:

- **[LAWYER]**: wording or a legal position the client's lawyer must write or confirm.
- **[CLIENT]**: a business decision for the client (Gocha), not for us.
- **[FACT]**: what the code does today. Safe to describe, but the lawyer chooses the words.

Everything here must be published on gocha.ai **before** the first store build from
`phase/3` is submitted, and before any switch below is turned on in production.

## 1. Privacy policy: new sections

### 1.1 Business listings and photos [FACT]

- A business owner enters the business name, category, description, address, website,
  phone, email and opening hours. An approved listing is public: in Discover, on its
  page, and through the directory API, which needs no sign-in.
- Photos (cover, gallery, catalog items) are uploaded by the owner and re-encoded on our
  server without EXIF or location data. They are public with the listing. For each
  photo we store who confirmed the rights statement, when, and which wording version
  (`owner-rights-2026-12`). The in-app statement reads: "I own these photos or have the
  right to use them. They are not customer photos or photos copied from Google."
- Only the Google `place_id` of a listing is stored; no Google reviews or Google photos.
- **[LAWYER]** Whether the rights statement wording above is enough, and what Gocha does
  when a rights holder complains (takedown contact, timeline).

### 1.2 AI business draft and website reading [FACT] (built, switched off)

- Only when the switch `GOCHA_BUSINESS_EXTRACTION_ENABLED` is on, and only for an owner
  who allowed AI features.
- The owner may give their website address. Our server fetches up to 5 public pages of
  that site as `GochaBot/1.0 (+https://gocha.ai)`, obeying robots.txt, and keeps the
  text and image links of the 5 most recent reads per business.
- The owner may upload menu or price-list photos and PDFs (private storage).
- The website text and the uploaded files are sent to **OpenAI** to draft the listing and
  catalog. Nothing is published until the owner reviews and applies it. The draft and
  the uploaded files are deleted when the owner applies the draft, or after 30 days.
- The owner can also import images from their own website into their photos (the same
  rights statement applies).
- **[LAWYER]** Reading a website the owner names: the owner's confirmation that it is
  their site, and whether any notice to the site's operator is needed.
- **[LAWYER]** The existing OpenAI wording must now also cover business website text and
  menu files (plus voice audio from 2-08 if that ships).

### 1.3 Business verification documents [FACT]

- An owner may upload a photo or PDF (licence, registration certificate) to get the
  Verified badge. Private storage, never shown on the listing, visible only to Gocha
  admins through short-lived signed links. **(3-17)** Every view by an admin is written to
  the audit log.
- Deleted when the owner's account is deleted. **Known gap (reported, not fixed in this
  docs task):** deleting only the business listing removes the database row but leaves
  the document file on the private disk.
- **[LAWYER]** Retention for approved and rejected documents (today: kept until the
  account is deleted), and the legal basis for asking for them.

### 1.4 Orders and reservations [FACT]

- A customer can send an order (items, options, quantities, prices, total, pickup or
  delivery, a delivery address, a note) or a reservation request (service, date, time,
  party size, note) to a business from its page or its chat.
- The order is stored on our server, linked to the customer, and shown to that business
  and to the customer: as a card in the business chat, in Order history and on the
  owner's Orders screen, with a status history (who changed it and when).
- Business chat messages are handled like any other chat, including AI features
  (Catch Up, translation) for users who allowed them.
- On account deletion: open orders and reservations are cancelled (a refund is requested
  on anything paid). Orders and reservations stay as records of the sale **without** the
  customer link, and the delivery address and notes are cleared. A paid order still
  being fulfilled keeps its address until it is delivered or closed.
- **[LAWYER]** How long sale records are kept, and the legal basis (tax, accounting,
  disputes). Today: for ever, unlinked.
- **[LAWYER]** That the business receives the customer's order details and address, and
  becomes responsible for its own use of them.

### 1.5 Payments with Stripe [FACT] (built, switched off; web only)

- Payments use **Stripe Connect with direct charges**: each business has its own Stripe
  account and is the seller. Stripe's processing fees are charged to the business. Gocha
  takes a platform fee (default 1%) from each payment as a Stripe application fee.
- The customer types card details into **Stripe's own form** (loaded from
  `js.stripe.com`). Card data goes only to Stripe; Gocha's servers never receive or
  store it. Stripe may use device and browsing signals on that form for fraud
  prevention under its own policy.
- Gocha stores: Stripe ids of the payment, charge, refunds, disputes and payouts,
  amounts, currency, statuses, a Stripe decline code (never a message), and a ledger of
  gross, Stripe fee, Gocha fee and net per Stripe balance transaction. Webhook events
  are stored by event id, type, account and object id only, never their contents.
- To create a business's Stripe account Gocha sends Stripe the business name, website,
  the owner's account email and Gocha's business id. Identity and bank details for
  onboarding are entered on Stripe's hosted pages and collected by Stripe.
- In this build the **iOS and Android apps take no payment** (no payment sheet); only
  the web app can, once switched on. Apple Pay and Google Pay are only offered through
  Stripe's web form for now.
- **[LAWYER]** How to describe Stripe: Gocha's processor, the business's processor, or an
  independent controller (affects the Play "Shared" answers, see
  `data-safety-questionnaire.md` → "Phase 3").
- **[LAWYER]** Link to Stripe's privacy policy, and how Stripe's own terms for connected
  accounts are presented to businesses (Stripe-hosted onboarding is expected to show
  them; confirm in Stripe's Connect documentation and refer to them in the merchant
  terms).

### 1.6 Moderation and account disable [FACT]

- Gocha admins can approve or reject listings, **(3-17)** suspend a listing (hidden
  from Discover; no new chats, orders or reservations; the owner sees the reason) and
  **(3-17)** disable an account (every sign-in revoked, new sign-ins refused). Admins can
  see a user's profile details but not message content.
- Every admin action is written to an append-only audit log (admin, action, target,
  before/after values, the admin's IP address and browser, time). Nothing deletes it.
- **[LAWYER]** Retention of the admin audit log (today: for ever, by design).
- **[LAWYER/CLIENT]** **(3-17)** A disabled user cannot sign in, so cannot use in-app
  account deletion: the policy and the delete-account page must give the email route
  (support@gocha.ai), and say whether a disabled account's data is kept for a while
  first (abuse cases).

### 1.7 Data retained after account deletion (replace the current paragraph) [FACT]

Removed: the account, messages, statuses, profile cards, businesses (with catalogs,
photos, AI drafts, menu uploads, verification documents), uploaded files and sign-in
tokens. Kept: reports filed about the user (moderation); orders and reservations without
the user link and without what the customer typed; payment ledger, refunds, disputes and
payouts (no card data); the admin audit log. Stripe keeps its own records under its
policy; a business's Stripe account stays with the business owner at Stripe.

## 2. Terms for all users: new sections [LAWYER]

- Gocha is a platform: **the business, not Gocha, is the seller** of what is ordered or
  booked, and is responsible for the goods, services, prices, delivery and quality.
- Orders: an unpaid order holds stock for 15 minutes and then expires; a customer can
  cancel before payment; after payment only the business can cancel, which refunds the
  customer, except for a pickup nobody collected or a delivery that failed at the door,
  where the business may keep the payment (rules in `docs/design/orders.md` section 3). The terms should describe this
  without promising timing that Stripe or banks control.
- Reservations: today free requests that the business confirms or declines (Q12).
- **[CLIENT]** Customer refund policy: who decides a refund (the business), whether
  Gocha ever intervenes, and how a customer complains. Refunds may also be made by the
  business from its Stripe Dashboard (Q16), which Gocha records but cannot prevent.
- Prohibited listings and content (also needed for the App Store and Play policies):
  no digital goods or in-app content sold through orders, no illegal or restricted goods.
- Gocha may suspend listings and disable accounts **(3-17)**; the reasons and any appeal
  route are **[CLIENT]**.

## 3. Merchant terms for businesses [CLIENT + LAWYER]

None of this exists yet. `docs/design/payments-stripe.md` section 12 lists what they must
cover. Facts the code enforces, so the terms must not contradict them:

- Fee: a percentage set by Gocha's admins (default 1%, maximum 10% in code), copied onto
  each order when it is created, so a change applies to new orders only. Rounded half up
  in the smallest currency unit, taken on the whole order total (Q18).
- Refunds: by default Gocha returns its fee in proportion when an order is refunded (Q9,
  an admin setting), and keeps it when the business loses a dispute (Q9b; it can be
  refunded by hand).
- A business can take paid orders only after Stripe marks its account able to charge.
  Stripe decides identity checks, payouts and disputes; Gocha does not promise any of
  them.
- Stripe processing fees and losses are carried by the business's Stripe account
  (full-dashboard account; Stripe carries negative balances per its own terms).
- Launch country and currency: United States and USD in config (Q13), not decided.
- The business updates order status by hand; there is no courier tracking.
- Verification documents, suspension and its effects **(3-17)**: open orders stay with
  the owner to finish, no new orders while suspended.
- Banned goods, and no digital goods (Apple and Google payment rules).

## 4. Wording limits (do not write these)

- Do not say Stripe, Apple or Google have approved Gocha, its payments, or any business.
- Do not say "end-to-end encrypted" for chats or calls.
- Do not say payments work in the iOS or Android app until the native sheet ships.
- Do not say AI drafts are accurate or reviewed by Gocha: the owner reviews them.
- Do not say a Verified badge guarantees the business; it means an admin approved a
  document.

## 5. Decisions needed (owner, client or lawyer)

| # | Decision | Who | Default in code today |
|---|---|---|---|
| Q9 | Is Gocha's fee returned on a refund? | Client | Yes, in proportion (admin setting) |
| Q9b | Is the fee kept when a business loses a dispute? | Client | Yes, kept |
| Q12 | Reservations free, paid in full, or deposit? | Client | Free requests (`GOCHA_RESERVATION_PAYMENT=none`); full payment built, deposits not built |
| Q13 | Launch country and currency | Client | US / USD in config |
| Q15 | Payment methods at launch | Client | Cards (with Apple Pay and Google Pay wallets on the web) |
| Q16 | Refunds from the Stripe Dashboard allowed? | Client | Yes (cannot be prevented); Gocha records them |
| Q17 | Receipts | Client | The order card in chat; no Stripe email receipt |
| Q18 | Fee on the whole total? | Client | Yes |
| D1 | Merchant terms for businesses | Client + lawyer | none exist |
| D2 | Customer refund policy and complaints route | Client + lawyer | none exists |
| D3 | Wording that the business is the seller | Lawyer | none exists |
| D4 | Retention of sale records after account deletion | Lawyer | kept for ever, unlinked |
| D5 | Retention of verification documents (approved and rejected) | Lawyer | until account deletion |
| D6 | Retention of the admin audit log | Lawyer | for ever |
| D7 | Stripe: processor or independent party (Play "Shared" answers) | Lawyer | treated as not shared |
| D8 | Rights statement wording and takedown process for photos | Lawyer | statement version `owner-rights-2026-12` |
| D9 | Website reading of owner-named sites (notice, confirmation) | Lawyer | robots.txt obeyed, owner-named site only |
| D10 | Disabled accounts: deletion route and any hold period **(3-17)** | Client + lawyer | email only, no hold defined |
| D11 | Translations of the policy and terms (the app has 8 languages; consent text is English until approved) | Client | English only |
| D12 | Whether to show the Order button while payments are off (priced orders can be placed but not paid, then expire) | Owner | shown, card says "Payments are coming soon" |
