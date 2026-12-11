# App Review Information (paste into App Store Connect)

**Sign-in required:** Yes

**User name:** `google-review@gocha.ai`
**Password:** _the value of `GOCHA_REVIEW_LOGIN_PASSWORD` in Infisical (project `gocha`). Do not commit it._

## Notes for the reviewer

1. On the first screen tap **Sign in**, type `google-review@gocha.ai` and a
   **Password** field appears. Enter the password and tap Continue. No code is needed.
2. A one-time "Before you continue" screen asks you to agree to the community
   rules and to choose whether to allow AI features. Agree and tap Continue.
3. Sign-in on iPhone uses email. Phone sign-in is only available on the web
   version (https://app.gocha.ai).

**User-generated content safety (Guideline 1.2):**
- Report a chat: open a chat, menu (top right) → Report. Report one message:
  long-press a message → Report message. Report a status: open it → flag icon.
- Block: open a chat → menu → Block (in a group, long-press a member's message →
  Block). Blocked people cannot message you and are hidden from search and statuses.
- Terms: agreed on the "Before you continue" screen; the Terms of Use and Privacy
  Policy open from Settings.
- Reports are reviewed within 24 hours (support@gocha.ai).

**Account deletion (Guideline 5.1.1(v)):** Settings → scroll to the bottom →
**Delete account**.

**AI (Guideline 5.1.2):** AI features are off until the user turns them on.
Message text is sent to OpenAI only for translation, Catch Up summaries and
Gocha AI, and only with the user's permission. Settings → AI features turns them
off again.

**Contact:** support@gocha.ai

---

## Phase 3 (Gocha Business): additions for the first build from `phase/3`

Checked against `origin/phase/3` at `73a8c8e` (2026-12-12) by reading the code.
Nothing here has been tried with the review account on production yet.

### Owner setup before submitting (production)

The review account (`google-review@gocha.ai`, created by
`gocha:sync-review-login-user`) is a plain user: no business, no admin rights, no
orders. Nothing in the code seeds demo businesses in production. For a reviewer to
see the business and order features, the owner sets up, on production, before
submitting:

1. **A demo business owned by a separate staff account** (not the review account,
   because nobody can order from their own business): approved by an admin,
   "Customers can message" on, a catalog with at least one product and one service
   (a service makes the Book button appear; a product makes the Order button
   appear), and a photo or two.
2. Someone able to answer the demo business's chat and confirm a booking during
   review, or leave that out of the notes below.
3. Optional: a listing owned by the review account itself, approved, so the
   reviewer sees the owner side with real data. Without it the reviewer can still
   create one (it stays "in review" until an admin approves it).

**Owner decision:** an approved demo business is public in Discover to every user.
Name it so nobody mistakes it for a real shop (for example "Gocha Demo Café
(sample)"), or accept that. The code has no way to show a listing only to the
review account.

Keep the state ready: unpaid orders expire after 15 minutes
(`GOCHA_ORDER_PAYMENT_WINDOW_MINUTES`), and a reservation request nobody answers is
cancelled by the scheduler at its start time. Both need the server cron.

### Notes for the reviewer (paste below the existing notes)

**Businesses, ordering and booking (new in this version):**
- Discover tab → **Businesses**: search and categories. Open "Gocha Demo Café
  (sample)" (adjust to the demo name). Tap **Message** to chat with the business.
- On the business page tap **Book** → choose the service, date, time and number of
  people → **Request booking**. A booking card appears in the chat with the
  business; the business confirms or declines it on the same card. [Only if
  someone answers during review: "We will confirm requests during review hours."]
- Tap **Order** to pick items and choose pickup or delivery. **Payments are not
  switched on in this version**: the order card says "Payments are coming soon"
  and the Pay button is disabled. No money can be taken in the app, and no
  digital goods or in-app content are sold: businesses sell physical goods and
  real-world services used outside the app.
- Settings → **Order history** lists your orders and bookings.

**For business owners:**
- Settings → **List a new business** (or **My business listings**). A new
  listing is reviewed by Gocha before it appears in Discover.
- On a listing: **Catalog** (products and services), **Photos** (you must confirm
  you own the photos), **Verification** (upload a licence or registration
  document; only Gocha's review team sees it), **Orders** (incoming orders and
  bookings, one-tap status updates).
- [Only if `GOCHA_BUSINESS_EXTRACTION_ENABLED` is on in production at review
  time: "**Set up with AI** on the listing form drafts the listing from your
  website or a menu photo. It is available only after you allow AI features
  (Settings → AI features), and nothing is published until you review it."]

**Moderation:** listings are approved by Gocha's team before they are public. A
business chat can be reported and blocked like any chat (see above).

### What not to write

- Do not say payments work, or mention Apple Pay or Google Pay: the native apps
  have no payment sheet in this build and the server switch is off. When payments
  ship, the notes must explain the Stripe flow and Apple must see it working.
- Do not promise review timing or approval by Apple, Google or Stripe.
- Do not mention the web admin (`/admin`): it is staff-only and not part of the app.
- Do not mention the AI setup unless its switch is on in production.

### Google Play

Play Console → App content → **App access**: paste the same sign-in steps and the
"Businesses, ordering and booking" block above.

### Review risks to know about (owner decisions, not promises)

- With payments off, the Order button still shows for products, the order sheet's
  last step says "You pay from the order card", and the card then says "Payments
  are coming soon". A reviewer may read this as an unfinished feature (App Review
  guideline 2.1). Options: accept it, or ask for the Order entry to be hidden while
  `payments.enabled` is false (an app change, not part of this docs task).
- If the demo business is not answered during review, a booking stays "requested".
