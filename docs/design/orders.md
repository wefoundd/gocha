# Orders and reservations (3-10)

The backend state machines for buying from a business's catalog (`docs/design/catalog.md`). No app UI and no payment provider here: 3-11 builds the chat cards, 3-12 the business screen, 3-14 Stripe.

**Built, not live.** No screen creates an order yet, and until 3-14 nothing in production can mark an order paid, so a priced order placed through the API expires after the payment window.

## 1. Rules that must not be broken

- **Every status change goes through `App\Services\Commerce\CommerceService`.** Nothing else writes `orders.status`, `reservations.status`, or `catalog_items.stock` for an order.
- **No client call marks an order paid, refunded or expired.** There is no route for it. `markOrderPaid` and `markOrderRefunded` are service methods for the payment webhook (3-14); expiry is the scheduled command.
- **Money is integer minor units**, one currency per order (the business's catalog currency). Lines are a copy of the catalog made at creation and are never updated.
- Each change is one transaction on rows read again under a lock, checked against the transition table, and written to the audit trail.

## 2. Tables

`orders`: `kind` (`order`, or `reservation` for the payment of a paid reservation), `business_listing_id`, `business_name` (copy), `customer_user_id`, `conversation_id`, `status`, `fulfilment_type` (`delivery|pickup`), `delivery_address`, `pickup_note`, `customer_note`, `currency`, `total_minor`, `fee_bps`, `fee_minor`, `payment_intent_id` (unique), `idempotency_key` + `request_hash` (unique per customer), `expires_at`, `paid_at`, `refund_requested_at`, `refunded_at`, `cancelled_at`, `stock_released_at`.

`order_lines`: `catalog_item_id`, and copies: `item_type`, `name`, `unit_price_minor`, `options` (`[{groupId, group, valueId, value, priceDeltaMinor}]`), `options_total_minor`, `quantity`, `line_total_minor`, `duration_minutes`, `stock_decremented`.

`reservations`: business, customer, conversation, `catalog_item_id`, copies `service_name`, `duration_minutes`, `price_minor`, `currency`; `starts_at`, `ends_at` (UTC, whole minutes), `party_size`, `customer_note`, `status`, `payment_mode` (`none|full`), `order_id` (the payment, unique), idempotency columns.

`commerce_transitions` (audit trail, insert only): `subject_type` (`order|reservation`), `subject_id`, `actor` (`customer|business|system`), `actor_user_id`, `from_status` (NULL on creation), `to_status`, `reason` (a code), `note` (the person's words), `created_at`.

Business, customer and item links are nullable and become NULL when the row they point at is deleted: an order is a record of a sale. Account deletion also clears the address and notes the customer typed.

**Fee columns: NULL.** `fee_bps` and `fee_minor` are nullable and nothing in 3-10 writes them. The percentage comes from an admin setting that does not exist yet and its rounding and refund rule (Q9) belong to 3-14; a config default stamped on real orders now would be a number 3-14 has to distrust. 3-14 sets both in `CommerceService::createOrder` and `createReservation`, at the two lines marked `3-14 snapshots the fee here`.

## 3. Order states

```
draft → awaiting_payment → paid → received → preparing → out_for_delivery → delivered   (delivery)
                                                       → ready            → completed   (pickup)
side branches: cancelled, expired, refunded
```

| From | To | Who |
|---|---|---|
| (new) | `draft` or `awaiting_payment` | customer (create; `draft: true` for a draft) |
| `draft` | `awaiting_payment` | customer (submit) |
| `draft` | `cancelled` | customer |
| `awaiting_payment` | `cancelled` | customer, business |
| `draft`, `awaiting_payment` | `expired` | system (expiry job) |
| `awaiting_payment` | `paid` | system (payment webhook; or at once when the total is 0) |
| `paid` | `received` | business |
| `received` | `preparing` | business |
| `preparing` | `out_for_delivery` (delivery) or `ready` (pickup) | business |
| `out_for_delivery` | `delivered` | business |
| `ready` | `completed` | business |
| `paid`, `received`, `preparing`, `out_for_delivery`, `ready` | `cancelled` | business (decline or cancel, with the refund flag) |
| any state where money was taken, plus `cancelled` / `expired` after a late payment | `refunded` | system (refund webhook) |

Everything else is refused. The table is `App\Support\OrderTransitions`; `OrderTest::test_the_transition_table_is_exactly_this` pins every cell.

- **Customer**: create, submit a draft, cancel before paid. Never after.
- **Business owner**: the fulfilment steps and cancel. A cancel of a paid order takes `refund` (default true), which sets `refund_requested_at`; 3-14 makes the refund and then calls `markOrderRefunded`. An order is not shown to the business while it is a draft.
- **System**: `paid`, `refunded`, `expired`.
- A draft holds stock like any unpaid order and expires on the same timer; submit starts the payment window again. Drafts exist for the AI ordering flow (4-09).
- An order whose total is 0 has nothing to pay and goes to `paid` at once (reason `nothing_to_pay`).

Refusals (`OrderException`, body `{code, message, status?, itemId?}`):

| Code | HTTP | When |
|---|---|---|
| `ALREADY_IN_STATUS` | 409 | A stale second tap: it is already in that status. Body carries `status` |
| `INVALID_TRANSITION` | 409 | Not allowed from the current status, or not by this actor. Body carries `status` |
| `WRONG_FULFILMENT` | 422 | `out_for_delivery` on a pickup order, `ready` on a delivery order |
| `VALIDATION_ERROR` | 422 | A status a business cannot ask for (`paid`, `refunded`, `expired`, ...) |
| `RESERVATION_ORDER` | 422 | The order is a reservation's payment: change the reservation |
| `OUT_OF_STOCK`, `ITEM_UNAVAILABLE`, `BUSINESS_UNAVAILABLE` | 409 | Creation: stock, a hidden / deleted / foreign item, business no longer approved |
| `INVALID_OPTIONS`, `ITEM_NOT_ORDERABLE`, `INVALID_CONVERSATION`, `IDEMPOTENCY_KEY_REUSED` | 422 | Creation: option tampering, a service in an order, a chat that is not this customer's business chat, a key reused for a different request |
| `TOO_MANY_OPEN_ORDERS` | 409 | More than 5 unpaid orders at once (each holds stock) |
| `FORBIDDEN` | 403 | Own business, a block either way, or not your order |

## 4. Reservation states

```
requested → confirmed → completed | no_show | cancelled
          → declined
          → cancelled
```

A reservation is for one `service` catalog item with `duration_minutes`, at a start time, with a party size.

| From | To | Who |
|---|---|---|
| (new) | `requested` | customer |
| `requested` | `confirmed`, `declined` | business |
| `requested` | `cancelled` | customer; system (payment expired, or nobody answered by the start time) |
| `confirmed` | `completed`, `no_show` | business, only once it has started (`TOO_EARLY` 422 before) |
| `confirmed` | `cancelled` | business; customer until it starts (`TOO_LATE` 409 after) |

Table: `App\Support\ReservationTransitions`. Extra codes: `SLOT_FULL` 409, `ITEM_NOT_BOOKABLE` 422 (not a service), `PAYMENT_PENDING` 409, `TOO_MANY_OPEN_RESERVATIONS` 409, `INVALID_TIME` 422.

**Capacity.** One number: `orders.reservations.capacity_per_service` (default 1), the bookings of one service that may overlap in time. A booking holds `[starts_at, starts_at + duration)` while it is `requested` or `confirmed`. A new booking is refused when, at any moment inside its time, the existing bookings already reach the capacity. Back-to-back bookings do not overlap. There are no opening hours, no slot grid and no per-business or per-service setting yet; `CommerceService::slotCapacity()` is the one place to add one. Party size is stored, not counted.

**Paid or free (Q12, not answered).** Both work. `orders.reservations.payment` is `none` (default) or `full`; `CommerceService::reservationPaymentMode()` is the one place to make it a business or service setting. A service priced 0 is always free.

- `none`: a request with no payment. Requested → confirmed → completed.
- `full`: creating the reservation also creates a linked order (`kind = reservation`, one line, total = the service price) in `awaiting_payment`. The customer pays it like any order. The reservation cannot be confirmed until that order is `paid`. The order has no fulfilment steps and cannot be changed through the order routes; it follows the reservation:

| Reservation move | Linked order |
|---|---|
| declined | `cancelled`, refund requested if it was paid (always) |
| cancelled by the customer before confirmation | `cancelled`, refund requested if paid |
| cancelled by the customer after confirmation | `cancelled`, **no** refund requested: the business decides |
| cancelled by the business | `cancelled`, refund requested unless `refund: false` |
| completed or no-show | `completed` (the business keeps the payment) |
| payment window passed unpaid | order `expired`, reservation `cancelled` by the system, slot free |
| nobody answered by the start time | reservation `cancelled`, order `cancelled`, refund requested if paid |

Why this shape: one payment path for goods and bookings (3-14 handles only orders), and the fee applies only to paid amounts. Paying at request time keeps the flow "one card, one sheet, payment sheet". A deposit is not built: it needs Q12 answered; it would be a third `payment_mode` with a smaller order total. The refund rule after confirmation is a default until the client's terms say otherwise.

## 5. Locks and concurrency

Lock order, always the same, so two requests cannot deadlock:

1. the reservation row, when one is involved,
2. the order row,
3. catalog item rows, one by one in ascending id (deleted ones included).

- **Stock**: create locks every item of the cart, checks, then decrements on the locked rows, all in one transaction. A cart that cannot be filled takes nothing. `stock` NULL is unlimited and never blocks.
- **Slots**: the service's catalog row is the lock for its bookings: count the overlaps, then insert, under that lock.
- **The item locks are the first statement of a create transaction.** MySQL (REPEATABLE READ) fixes what plain SELECTs see at the first plain SELECT. Taken after the lock, that view includes the booking the previous lock holder just committed; taken before, the overlap count is stale and a slot is booked twice. So `CommerceService` create methods must not run inside an outer transaction that has already read.
- **Stock goes back** when an order is cancelled, expires or is refunded from `draft`, `awaiting_payment`, `paid` or `received`. From `preparing` on nothing comes back: the goods may be made, the owner recounts. An item the owner has since made unlimited gets nothing back. The state machine allows this once per order; `stock_released_at` is a second guard.
- **Idempotent create**: `idempotencyKey` (body, or the `Idempotency-Key` header; 8 to 64 characters) is required. The same key from the same customer returns the first order (200 instead of 201) and takes no stock; the same key with a different body is 422 `IDEMPOTENCY_KEY_REUSED`. Two identical requests at the same moment: the unique index stops the second, its transaction rolls back and it returns the first order.
- **Tests**: `CommerceConcurrencyTest` runs real concurrent PHP processes against MySQL / MariaDB (CI job "API row-lock tests (MariaDB)"; skipped on SQLite, which has no row locks). Twelve buyers for five items, carts sharing items in opposite order, one key sent six times, eight customers for one slot, expiry racing a payment. `OrderTest` and `ReservationTest` cover the same rules one request at a time.

## 6. Expiry

`php artisan gocha:orders-expire`, every minute (`Console\Kernel`). Needs the server cron to run `schedule:run`, like the other scheduled commands.

- Unpaid orders (`draft`, `awaiting_payment`) past `expires_at` (creation or submit + `orders.payment_window_minutes`, default 15, `GOCHA_ORDER_PAYMENT_WINDOW_MINUTES`) become `expired`; their stock goes back and a linked reservation is cancelled.
- Reservation requests still `requested` at their start time are cancelled (and refunded if paid).
- Each row is checked again under its lock, so a second run, or two runs at once, change nothing.

## 7. API

All under `auth:sanctum`. Creation is limited to `orders.create_per_minute` (10) per user (`throttle:orders-create`).

| Method | Path | Who | Notes |
|---|---|---|---|
| POST | `/businesses/{id}/orders` | customer | `{idempotencyKey, fulfilment, address?, pickupNote?, note?, conversationId?, draft?, lines[{itemId, quantity, options[valueId]}]}` → 201 `{order}` (200 on a replay) |
| GET | `/orders` | customer | own orders, newest first; `status`, `limit` (max 50), `before` (id) → `{orders, paging{nextBefore}}` |
| GET | `/orders/{id}` | customer | `{order}` with `history` |
| POST | `/orders/{id}/submit`, `/orders/{id}/cancel` | customer | cancel takes `reason?` |
| GET | `/businesses/mine/{id}/orders`, `.../orders/{order}` | owner | drafts are left out |
| POST | `/businesses/mine/{id}/orders/{order}/transition` | owner | `{to, refund?, reason?}` |
| POST | `/businesses/{id}/reservations` | customer | `{idempotencyKey, itemId, startsAt (ISO 8601 with offset), partySize?, note?, conversationId?}` |
| GET | `/reservations`, `/reservations/{id}` | customer | |
| POST | `/reservations/{id}/cancel` | customer | |
| GET | `/businesses/mine/{id}/reservations`, `.../reservations/{r}` | owner | |
| POST | `/businesses/mine/{id}/reservations/{r}/transition` | owner | `{to: confirmed|declined|completed|no_show|cancelled, refund?, reason?}` |

Authorisation is by policy: `BusinessListingPolicy::placeOrder` (approved business, not your own, no block either way with its owner) and `manageOrders` (owner), `OrderPolicy` and `ReservationPolicy` (the customer). An unapproved business answers 404. Route binding is not scoped, so the business routes also check the order belongs to the business (404). The service checks the actor again under the lock. A block made after an order exists does not hide the order.

`conversationId`, when sent, must be the customer's business chat with that business (3-02).

Payloads are per viewer and carry flags like `message.post`: `nextStatuses` (where this viewer may move it now), `canCancel`, `canSubmit`. The business view adds `customerName`, `feeBps`, `feeMinor`.

## 8. What the next tasks must use

**3-11 (chat cards).** Create through `CommerceService::placeOrder` / `requestReservation` with the business chat's `conversationId`; never insert orders directly. Build the card from the order payload; show actions from `nextStatuses` / `canCancel`; send actions to the routes above. Treat 409 `ALREADY_IN_STATUS` / `INVALID_TRANSITION` as "refresh the card" (the body has the current `status`). 3-10 sends no realtime event or push: add them after commit at the two places a status is written, `moveOrder` and `moveReservation`.

**3-12 (business screen).** The business list and transition routes above. One-tap buttons come from `nextStatuses`. A reservation's payment order is not in the order list; it is `reservation.payment`.

**3-14 (Stripe).**
- Create the PaymentIntent for an `awaiting_payment` order with a Stripe idempotency key built from the order id, then `attachPaymentIntent(orderId, intentId)`: one intent per order, a second call returns the first id.
- The verified webhook calls `markOrderPaid(orderId, intentId, amountMinor, currency)`. It is safe to repeat. It refuses a different intent (`PAYMENT_INTENT_MISMATCH`) or amount (`AMOUNT_MISMATCH`). If the order was cancelled or expired meanwhile it records the payment and requests a refund: check `$order->needsRefund()` and refund it.
- Refund every order where `needsRefund()` is true (business cancel, decline, late payment), then call `markOrderRefunded(orderId)` when the full refund is confirmed. A partial refund does not change the status; keep it in the ledger.
- Cancel the PaymentIntent when the order expires or is cancelled, so late payments stay rare. If a payment is in progress at the deadline, extend `expires_at` rather than racing the expiry job.
- Snapshot `fee_bps` / `fee_minor` at creation (section 2), and refuse paid orders for a business Stripe cannot charge.
- Until then, development only: `php artisan gocha:orders-dev-pay {order}` marks an order paid; it refuses to run outside `local` and `testing`.

## 9. Not handled here

- Deleting a business or an account with open paid orders: the orders stay (links become NULL) but nobody can move them. 3-14 / 3-17 should refuse or settle them first.
- A refund made outside the app on a live paid reservation marks the order `refunded` and leaves the reservation as it is.
- No notification of any kind is sent (3-11).
- 429 answers use the shared wording, which mentions sign-in attempts.
- MariaDB: the concurrency tests ran locally on MySQL 9.6 and run in CI on MariaDB 10.11; the production server's version was not checked.
