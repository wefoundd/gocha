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

`commerce_transitions` (audit trail, insert only): `subject_type` (`order|reservation`), `subject_id`, `actor` (`customer|business|system`), `actor_user_id`, `from_status` (NULL on creation), `to_status`, `reason` (a code from the fixed set in `App\Support\CommerceReason`; `CommerceService` refuses anything else, so the 48-character column never gets free text), `note` (the person's words), `created_at`.

`idempotency_key` on both tables is `ascii` / `ascii_bin` on MySQL and MariaDB, so it is compared byte for byte: `Key-1` and `key-1` are two keys (SQLite already compares bytes). Keys are `[A-Za-z0-9._:-]`, 8 to 64 characters.

Business, customer and item links are nullable and become NULL when the row they point at is deleted: an order is a record of a sale. What happens to open orders on deletion: section 9.

**Fee columns: NULL until 3-14** (now set at creation when payments are on; `docs/design/payments-stripe.md` section 15)**.** `fee_bps` and `fee_minor` are nullable and nothing in 3-10 writes them. The percentage comes from an admin setting that does not exist yet and its rounding and refund rule (Q9) belong to 3-14; a config default stamped on real orders now would be a number 3-14 has to distrust. 3-14 sets both in `CommerceService::createOrder` and `createReservation`, at the two lines marked `3-14 snapshots the fee here`.

## 3. Order states

```
draft → awaiting_payment → paid → received → preparing → out_for_delivery → delivered   (delivery)
                                                       → ready            → completed   (pickup)
side branches: cancelled, expired, refunded
```

| From | To | Who |
|---|---|---|
| (new) | `draft` or `awaiting_payment` | customer (create; `draft: true` for a draft) |
| `draft` | `awaiting_payment` | customer (submit; may name the business chat for the card, 4-09) |
| `draft` | `cancelled` | customer; system (account deletion) |
| `awaiting_payment` | `cancelled` | customer, business; system (account deletion) |
| `draft`, `awaiting_payment` | `expired` | system (expiry job) |
| `awaiting_payment` | `paid` | system (payment webhook; or at once when the total is 0) |
| `paid` | `received` | business |
| `received` | `preparing` | business |
| `preparing` | `out_for_delivery` (delivery) or `ready` (pickup) | business |
| `out_for_delivery` | `delivered` | business |
| `ready` | `completed` | business |
| `paid`, `received`, `preparing`, `out_for_delivery`, `ready` | `cancelled` | business (decline or cancel, with the refund flag); system (the business or its owner's account is deleted) |
| any state where money was taken, plus `cancelled` / `expired` after a late payment | `refunded` | system (refund webhook) |

Everything else is refused. The table is `App\Support\OrderTransitions`; `OrderTest::test_the_transition_table_is_exactly_this` pins every cell.

- **Customer**: create, submit a draft, cancel before paid. Never after.
- **Business owner**: the fulfilment steps and cancel. A cancel of a paid order requests a refund (`refund_requested_at`); 3-14 makes the refund and then calls `markOrderRefunded`. `refund: false` (the business keeps the payment) is accepted only from `ready` (a pickup nobody collected) or `out_for_delivery` (a delivery that failed at the door); from `paid`, `received` or `preparing` it is refused with 422 `REFUND_REQUIRED` and nothing changes. On an unpaid order the flag does not matter. `OrderTransitions::businessMayKeepPayment()` is the list. An order is not shown to the business while it is a draft.
- **System**: `paid`, `refunded`, `expired`, and the cancels of section 9.
- A draft holds stock like any unpaid order and expires on the same timer; submit starts the payment window again. Drafts exist for the AI ordering flow (4-09, built: `docs/design/ai-pipeline.md` section 18). Gocha AI makes one through `placeOrder` with `draft: true` and no chat, so the business sees nothing; only the customer submits, cancels or pays it. **Submit with a chat (4-09):** `POST /orders/{id}/submit` takes an optional `conversationId`, the customer's business chat with that business (checked like on create: 422 `INVALID_CONVERSATION`, 403 `BUSINESS_CHAT_UNAVAILABLE`). A draft that has no chat then gets its one card there, written after the commit (section 11), so the business is told like for any new order. Ignored when the draft already has a chat. Reservations have no draft state: an AI reservation draft is a proposal that stores nothing.
- An order whose total is 0 has nothing to pay and goes to `paid` at once (reason `nothing_to_pay`).

Refusals (`OrderException`, body `{code, message, status?, itemId?}`):

| Code | HTTP | When |
|---|---|---|
| `ALREADY_IN_STATUS` | 409 | A stale second tap: it is already in that status. Body carries `status` |
| `INVALID_TRANSITION` | 409 | Not allowed from the current status, or not by this actor. Body carries `status` |
| `WRONG_FULFILMENT` | 422 | `out_for_delivery` on a pickup order, `ready` on a delivery order |
| `VALIDATION_ERROR` | 422 | A status a business cannot ask for (`paid`, `refunded`, `expired`, ...) |
| `REFUND_REQUIRED` | 422 | A business cancel of a paid order with `refund: false` before `ready` / `out_for_delivery`. Body carries `status` |
| `RESERVATION_ORDER` | 422 | The order is a reservation's payment: change the reservation |
| `OUT_OF_STOCK`, `ITEM_UNAVAILABLE`, `BUSINESS_UNAVAILABLE` | 409 | Creation: stock, a hidden / deleted / foreign item, business no longer approved. `BUSINESS_UNAVAILABLE` also on submitting a draft |
| `INVALID_OPTIONS`, `ITEM_NOT_ORDERABLE`, `INVALID_CONVERSATION`, `IDEMPOTENCY_KEY_REUSED` | 422 | Creation: option tampering, a service in an order, a chat that is not this customer's business chat, a key reused for a different request |
| `TOO_MANY_OPEN_ORDERS` | 409 | More than 5 unpaid orders at once (each holds stock) |
| `FORBIDDEN` | 403 | Own business, a block either way (checked again when a draft is submitted), not your order, or the account was deleted while the request was in flight |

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
| `requested` | `cancelled` | customer; system (payment expired, nobody answered by the start time, or account deletion) |
| `confirmed` | `completed`, `no_show` | business, only once it has started (`TOO_EARLY` 422 before) |
| `confirmed` | `cancelled` | business; customer until it starts (`TOO_LATE` 409 after); system (account deletion) |

Table: `App\Support\ReservationTransitions`. Extra codes: `SLOT_FULL` 409, `ITEM_NOT_BOOKABLE` 422 (not a service), `PAYMENT_PENDING` 409, `TOO_MANY_OPEN_RESERVATIONS` 409, `INVALID_TIME` 422.

**Capacity.** One number: `orders.reservations.capacity_per_service` (default 1), the bookings of one service that may overlap in time. A booking holds `[starts_at, starts_at + duration)` while it is `requested` or `confirmed`. A new booking is refused when, at any moment inside its time, the existing bookings already reach the capacity. Back-to-back bookings do not overlap. The overlap query also has a lower bound, `starts_at > requested start − longest service` (`catalog.limits.max_duration_minutes`, 1440, or the service's own duration if longer), so it stays a short range on the `(catalog_item_id, status, starts_at)` index. That is safe because no booking is longer than the longest service allowed; lowering that limit below the duration of live bookings would hide them from the check. There are no opening hours, no slot grid and no per-business or per-service setting yet; `CommerceService::slotCapacity()` is the one place to add one. Party size is stored, not counted.

**Paid or free (Q12, not answered).** Both work. `orders.reservations.payment` is `none` (default) or `full`; `CommerceService::reservationPaymentMode()` is the one place to make it a business or service setting. A service priced 0 is always free.

- `none`: a request with no payment. Requested → confirmed → completed.
- `full`: creating the reservation also creates a linked order (`kind = reservation`, one line, total = the service price) in `awaiting_payment`. The customer pays it like any order. The reservation cannot be confirmed until that order is `paid`. The order has no fulfilment steps and cannot be changed through the order routes; it follows the reservation:

| Reservation move | Linked order |
|---|---|
| declined | `cancelled`, refund requested if it was paid (always) |
| cancelled by the customer before confirmation | `cancelled`, refund requested if paid |
| cancelled by the customer after confirmation | `cancelled`, **no** refund requested: the business decides |
| cancelled by the business | `cancelled`, refund requested if paid (always since 3-14; `refund: false` on a paid booking is 422 `REFUND_REQUIRED`) |
| completed or no-show | `completed` (the business keeps the payment) |
| payment window passed unpaid | order `expired`, reservation `cancelled` by the system, slot free |
| nobody answered by the start time | reservation `cancelled`, order `cancelled`, refund requested if paid |

Why this shape: one payment path for goods and bookings (3-14 handles only orders), and the fee applies only to paid amounts. Paying at request time keeps the flow "one card, one sheet, payment sheet". A deposit is not built: it needs Q12 answered; it would be a third `payment_mode` with a smaller order total. The refund rule after confirmation is a default until the client's terms say otherwise.

## 5. Locks and concurrency

Lock order, always the same, so two requests cannot deadlock:

0. the conversation row, shared, when a create names a chat, or a draft's submit does (4-09) (account deletion locks all the user's conversations, exclusively),
1. the acting user's row: the customer on create, submit and cancel; the owner on every business move; the deleting user on account deletion,
2. the business listing row: shared on create, before any existing order or reservation is locked (`lockOrder`, `lockReservation`) and before a ledger row is written (`LedgerService`); exclusive on business or account deletion and on every catalog write (`CatalogService`, item delete included). Account deletion takes all the businesses it involves in one pass, in ascending id: its own exclusive, those it buys from shared,
3. the reservation row, when one is involved,
4. the order row,
5. catalog item rows, one by one in ascending id (deleted ones included). A transaction that closes several orders or bookings (account or business deletion) takes every item it will write or check in one such pass, before it cancels anything.

The system calls (payment webhook, expiry job, refunds) start at step 2. Why each step is where it is:

- **The user row (1) is first** so the caps (below) hold, and because every audit row references the actor's user: that insert takes a shared lock on the user row, so a customer cancel that locked its order first would wait behind a create that holds the user row and wants the cancel's items. Nothing else in the app takes the user row before a conversation, listing, order or item.
- **Chat writes outside commerce keep the same order** (PR #125 review): conversation, then users, then a message. Suggested replies (`SuggestedReplyService::store`) lock the conversation shared, the users, then the question's message; a delete for everyone (`MessageDeletionService`) locks the conversation `FOR UPDATE` before its message (it used to lock the message first and write the conversation last, a deadlock with the store); a group-post action locks the actor's user row shared before the post (its response insert takes that lock anyway). `SuggestedRepliesConcurrencyTest` forces the store against a delete for everyone on MariaDB.
- **The conversation (0) comes before the user** because a message send locks the conversation, then its insert locks the sender's user row. An order insert locks its conversation row (foreign key), so a create holding the user row would deadlock with a send in the same chat. Account deletion locks the user's conversations (and the business chats of the businesses it owns) before the user for the same reason.
- **The listing (2) comes before items** because `CatalogService::update` locks the listing, then the item, and an order insert takes a shared lock on its listing (foreign key). Taking it early, shared, removes that cycle and makes business deletion wait for creates in flight.
- **The listing (2) comes before an existing order or reservation too**, because a status change takes it anyway. The business foreign key of `orders` and of `reservations` uses the `(business_listing_id, status)` index, so an UPDATE of `status` rewrites an entry of the foreign key's index and InnoDB checks the key again: a shared lock on the business row, in the middle of the UPDATE, after the order lock and the item locks (a reservation's UPDATE checks the catalog item's key first, through `(catalog_item_id, status, starts_at)`). Account and business deletion lock the business exclusively, then every order and reservation of it through that index (the index entry first, then the row); `CatalogService` locks the business, then an item. A customer cancel, a payment, an expiry or a refund that held its order ran into them two ways: its UPDATE wanted the business row the deletion held, or the index entry the deletion had locked while it waited for the order row. InnoDB killed one with 1213 (seen in CI on the owner-deletion test, PR #118, and forced by tests). `lockOrder` and `lockReservation` now read the business id unlocked (it only ever becomes NULL) and lock the business row, shared, first. The same index rule covers the catalog and the ledger: an item's soft delete rewrites its `(business_listing_id, deleted_at, sort_order)` entry, so `CatalogService::delete` locks the business first; a `payment_ledger` INSERT checks its business and order keys, so `LedgerService` locks the business, shared, and stores the order's business link as it is under that lock (a copy read before a deletion committed failed its key, 1452).
- **Unlocked reads fix the snapshot.** MySQL fixes what plain reads see at the first plain read of the transaction (below). The unlocked business-id reads in `lockOrder` and `lockReservation`, and the reads of the businesses to lock in `settleAccountDeletion`, are such first reads, taken before the lock waits. What the code reads unlocked after them is written once (order lines, the reservation link, the chat card message), never changes (a business's owner), is exact for another reason (the deleting customer's own order and reservation ids: every create holds its customer, so all of them were committed before the deletion locked the user), or is already serialised by an earlier lock; anything that can change is read from the locked rows. The comments on `lockOrder` and `settleDeletion` list each read. One consequence: a chat card committed after the snapshot would be missed by `CommerceCards::announce`, which skips both the card refresh and the status push then; no carded order or booking can be in that gap (the deletion locks the chats first).
- **Caps**: `max_open_unpaid_per_customer` (5) and `max_pending_reservations_per_customer` (5) are counted inside the create transaction, after all the locks. Two orders from one customer at the same moment cannot both pass the count.
- A transaction that settles many rows (account deletion) locks all its reservations, then all its orders, then all the items it needs in one ascending pass (the products of the orders that give stock back, the services of the bookings it cancels, whose status UPDATE checks the item key), before it cancels anything. Others lock one reservation and one order at a time, so this keeps the order. Settled order by order, it held the item of one order and waited for the item of the next, while a new order at a business the deleting customer buys from (held only shared, so the create does not queue behind the deletion) held the second item and waited for the first: a deadlock in which the create, with one attempt, was the likely victim (a 500).
- The deleting customer's own reservations and orders are locked by primary key, from an unlocked read of their ids (exact, see above), not with a locking scan of the customer index: that scan also locks the gap after the customer's entries, so another customer's order whose `(customer_user_id, idempotency_key)` entry fell there (a first order, say) waited on its INSERT for the deletion while holding the items the deletion wanted. The rows of a business being deleted are still found with a locking scan of the business index: it sees rows committed after the snapshot, and with the business held exclusively its gap locks stop no create at it. A create at a neighbouring business whose index entry falls in that gap still waits for the deletion; it deadlocks only if the deleting owner also has an unpaid order or an open booking there with one of the items the create holds, which is left to the retry.
- Two account deletions touching the same businesses take them in the same ascending pass (an owner and one of their customers, or two owners who buy from each other), so they queue instead of deadlocking. Any deadlock left is retried: `AccountDeletionService` runs its transaction up to 3 times (everything it does outside the database waits for the commit, so a rolled-back attempt leaves nothing behind; `AccountDeletionRetryTest` checks a refund job queued by an attempt that deadlocked is queued once). Laravel retries only an outermost transaction, so `AccountDeletionService::delete` throws a `LogicException` when called inside another one. Each lock wait of the deletion is capped at 10 s (`SET SESSION innodb_lock_wait_timeout`, set around the whole retrying transaction and restored afterwards, also when it fails; MySQL and MariaDB only), instead of 50 s. This caps each wait, not the request (one attempt can meet several waits), so it is not a hard bound, but a deletion normally answers well within nginx's default 60 s `fastcgi_read_timeout`. **MariaDB 11.6.2+:** its default `innodb_snapshot_isolation=ON` makes the locking reads of rows committed after the snapshot (which `settleDeletion` relies on) fail with error 1020, which Laravel does not retry; production must stay below 11.6 or set `innodb_snapshot_isolation=OFF`. A lock wait timeout is retried like a deadlock.

- **Stock**: create locks every item of the cart, checks, then decrements on the locked rows, all in one transaction. A cart that cannot be filled takes nothing. `stock` NULL is unlimited and never blocks.
- **Slots**: the service's catalog row is the lock for its bookings: count the overlaps, then insert, under that lock.
- **The locks are the first statements of a create transaction** (`lockForCreate`: steps 0, 1, 2, 5). MySQL (REPEATABLE READ) fixes what plain SELECTs see at the first plain SELECT; locking reads do not fix it. Taken after the locks, that view includes the booking or order the previous lock holder just committed; taken before, the overlap count or the cap is stale and a slot is booked twice. So `CommerceService` create methods must not run inside an outer transaction that has already read. The same holds for the deletion settling (section 9): `AccountDeletionService` and `BusinessListingService::delete` read what they need before their transaction.
- **Stock goes back** when an order is cancelled, expires or is refunded from `draft`, `awaiting_payment`, `paid` or `received`. From `preparing` on nothing comes back: the goods may be made, the owner recounts. An item the owner has since made unlimited gets nothing back. The state machine allows this once per order; `stock_released_at` is a second guard.
- **Idempotent create**: `idempotencyKey` (body, or the `Idempotency-Key` header; 8 to 64 characters) is required. The same key from the same customer returns the first order (200 instead of 201) and takes no stock; the same key with a different body is 422 `IDEMPOTENCY_KEY_REUSED`. Two identical requests at the same moment: the unique index stops the second, its transaction rolls back and it returns the first order.
- **Tests**: `CommerceConcurrencyTest` runs real concurrent PHP processes against MySQL / MariaDB (CI job "API row-lock tests (MariaDB)"; skipped on SQLite, which has no row locks). Twelve buyers for five items, carts sharing items in opposite order, one key sent six times, eight customers for one slot, expiry racing a payment, one customer sending eight orders (and eight reservations) past the cap of five, one customer's cancels, new orders and chat messages at once, an owner deleting their account while orders and messages arrive, a customer deleting theirs while ordering, and keys that differ only in case. 4-09: drafts submitted into the business chat (some twice at once) while messages, new orders and a cancel arrive; forced: a submit holding its chat, customer and business while the owner deletes their account, and a submit waiting at a chat a message send holds. Forced interleavings (not left to timing; the test holds a row until each worker waits for a lock, then checks InnoDB detected no deadlock, which the deletion retry would otherwise hide): a customer cancel, the expiry job and a reservation cancel each holding their row when the owner starts deleting their account; a customer deleting their account while the owner of a shop they buy from deletes theirs; two owners who buy from each other deleting at once; an owner deleting an item while deleting their account; a ledger row written while the owner deletes their account, both ways round; and a customer deleting their account while another customer places a first order with the same two items (the item order across orders and the customer index gap, above). Every test of the class, not only the forced ones, checks after it ran that InnoDB's deadlock counter did not move (MariaDB `Innodb_deadlocks`; on MySQL the `lock_deadlocks` metric of `information_schema.INNODB_METRICS`, enabled if off; marked incomplete where neither can be read). The counter is server-wide, so the class must run serially on a database server nothing else uses. `OrderTest`, `ReservationTest` and `CommerceDeletionTest` cover the same rules one request at a time.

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
| GET | `/orders` | customer | own orders, newest first; `status`, `group` (3-12), `limit` (max 50), `before` (id) → `{orders, paging{nextBefore}}` |
| GET | `/orders/{id}` | customer | `{order, card}` with `history`; `card` is the customer's order card (4-09; also on submit and cancel) |
| POST | `/orders/{id}/submit`, `/orders/{id}/cancel` | customer | submit takes `conversationId?` (4-09), cancel takes `reason?` |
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

**3-11 (chat cards).** Built: see section 11. Create through `CommerceService::placeOrder` / `requestReservation` with the business chat's `conversationId`; never insert orders directly. Build the card from the order payload; show actions from `nextStatuses` / `canCancel`; send actions to the routes above. Treat 409 `ALREADY_IN_STATUS` / `INVALID_TRANSITION` as "refresh the card" (the body has the current `status`). 3-10 sends no realtime event or push: add them after commit at the two places a status is written, `moveOrder` and `moveReservation`.

**3-12 (business screen).** The business list and transition routes above. One-tap buttons come from `nextStatuses`. A reservation's payment order is not in the order list; it is `reservation.payment`.

**Built in 3-12.** Every list route (orders and reservations, owner and customer) takes `group`, a list filter of several statuses: orders `active` (`paid` to `ready`), `awaiting_payment` (`draft`, `awaiting_payment`; a business never sees drafts), `done` (`delivered`, `completed`), `cancelled` (`cancelled`, `expired`, `refunded`); reservations `active` (`requested`, `confirmed`), `done` (`completed`, `no_show`), `cancelled` (`declined`, `cancelled`). `OrderStatus::listGroups()` / `ReservationStatus::listGroups()`; `OrderListFilterTest` pins that every status is in one group and that nothing crosses businesses. The app's rules (next step, refund choices) are in `mobile/gocha-app/src/business/orderActions.ts`. A business cancelling a paid reservation always refunds in the app: it never sends `refund: false` for a reservation (section 10 leaves that open).

**3-14 (Stripe).**
- Create the PaymentIntent for an `awaiting_payment` order with a Stripe idempotency key built from the order id, then `attachPaymentIntent(orderId, intentId)`: one intent per order, a second call returns the first id.
- The verified webhook calls `markOrderPaid(orderId, intentId, amountMinor, currency)`. It is safe to repeat. It refuses a different intent (`PAYMENT_INTENT_MISMATCH`) or amount (`AMOUNT_MISMATCH`). If the order was cancelled or expired meanwhile, or its business is gone (`business_listing_id` NULL or the row deleted; an open order is cancelled first with reason `business_deleted`), it records the payment and requests a refund, and never marks it paid: check `$order->needsRefund()` and refund it.
- Refund every order where `needsRefund()` is true (business cancel, decline, late payment, deletion), then call `markOrderRefunded(orderId, reason)` when the full refund is confirmed, with `reason` `refunded` (default) or `dispute_lost` (`CommerceReason::refund()`; anything else is an `InvalidArgumentException`). A partial refund does not change the status; keep it in the ledger.
- Cancel the PaymentIntent when the order expires or is cancelled, so late payments stay rare. If a payment is in progress at the deadline, extend `expires_at` rather than racing the expiry job.
- Snapshot `fee_bps` / `fee_minor` at creation (section 2), and refuse paid orders for a business Stripe cannot charge.
- Until then, development only: `php artisan gocha:orders-dev-pay {order}` marks an order paid; it refuses to run outside `local` and `testing`.

## 9. Deleting a business or an account

The stores require account deletion to be possible, so it is never refused. Instead, before anything cascades, `CommerceService` settles what would otherwise be left open with nobody able to move it. All moves are by the system and in the audit trail.

**The owner deletes their account** (`AccountDeletionService` → `settleAccountDeletion`), **or deletes one business** (`BusinessListingService::delete` → `settleBusinessDeletion`):

- every open order of the business (`draft` to `ready`) is cancelled, reason `business_deleted`, refund requested if it was paid; stock goes back as for any cancel;
- every open reservation (`requested`, `confirmed`) is cancelled, reason `business_deleted`; its payment order is cancelled with a refund requested if it was paid;
- finished orders (`delivered`, `completed`, ...) stay as records; their business link becomes NULL;
- a payment that arrives later for one of these orders is a late payment: recorded, refund requested, never `paid` (section 8).

**The customer deletes their account** (`settleAccountDeletion`):

- their unpaid orders (`draft`, `awaiting_payment`) and open reservations are cancelled, reason `customer_deleted`; a paid reservation's payment is refunded;
- their paid orders still being fulfilled (`paid` to `ready`) stay: the business has the money and delivers. Those orders keep `delivery_address`, `pickup_note` and `customer_note` until they reach a terminal state (`delivered`, `completed`, `cancelled`, `expired`, `refunded`); `CommerceService::moveOrder` clears the three fields on that move when the customer link is NULL;
- address and notes of their terminal orders, and the notes of all their reservations, are cleared at once.

Locking: the deletion locks the user's conversations, then the user, then, in one pass in ascending id, their businesses (exclusive) and the businesses they have orders or bookings with (shared), then every reservation and order the cascade will touch (the customer's own by primary key), then every item it needs in one ascending pass (section 5). An order sent while the deletion runs waits and is then refused (`BUSINESS_UNAVAILABLE`, or `FORBIDDEN` for the deleted customer), or got in first and is cancelled by it. A deadlock that gets through anyway is retried (up to 3 attempts, section 5). `CommerceDeletionTest` and the deletion cases of `CommerceConcurrencyTest` cover this.

## 10. Not handled here

- A business cancelling a paid **reservation** must refund it (changed in 3-14): `refund: false` on a confirmed, paid booking is refused with 422 `REFUND_REQUIRED`, like the order rule in section 3. The client's terms may still change this.
- An admin suspending a business (3-17) leaves its open orders and bookings with the owner and refuses new ones (`docs/design/admin.md` section 10.1). Unpaid orders expire on their timer; nothing is cancelled or refunded by the suspension.
- Account deletion racing a message send in one of the user's chats no longer deadlocks (section 5), but a message stored after the deletion committed fails on its sender reference; the app cannot get there because the user's tokens are gone.
- A refund made outside the app on a live paid reservation marks the order `refunded` and leaves the reservation as it is.
- 429 answers use the shared wording, which mentions sign-in attempts.
- MariaDB: the concurrency tests ran locally on MySQL 9.6 and run in CI on MariaDB 10.11; the production server's version was not checked.

## 11. Chat cards (3-11)

An order or reservation created with the customer's business chat as `conversationId` puts **one** card in that chat: a message of type `order` / `reservation` written as the customer, linked by `orders.message_id` / `reservations.message_id` (unique). `Commerce/CommerceCards` writes it after the create transaction (a replayed create returns the same card), locking conversation, customer, then the order or reservation (lock order of section 5). Without a chat there is no card. The chat-list line is `MessagePreview`: "Order: 2 items · $24.50", "Reservation: Fri 7:30 PM" (in the offset the customer booked from).

- **Only in business chats.** `POST /conversations/{id}/messages` refuses both types (422 `USE_ORDER_API` in a business chat, `BUSINESS_CHAT_ONLY` elsewhere). Creating an order or reservation into a business chat the business closed is 403 `BUSINESS_CHAT_UNAVAILABLE`. A card cannot be deleted for everyone (the order stays); delete-for-me works.
- **Drawn per viewer** by `OrderCardPresenter` / `ReservationCardPresenter` from `toPayload(role)`: `nextStatuses`, `canCancel`, `canSubmit` decide the buttons, so the card never offers a move the server would refuse. Table in `structured-card.md` section 3. `card.subject` carries ids, role and the money for the app.
- **Buttons go to the 3-10 routes** (`src/commerce/commerceCard.ts` `commerceStepFor`): customer cancel / submit, owner `transition` with `{to}`; a paid owner cancel sends `refund`, `false` only when the card's `keepPaymentAllowed` and the 3-12 rule `businessMayKeepPayment` (ready / out for delivery) both agree. Cancel and decline ask first in the 3-12 words (`confirmPlan`, `OrderConfirmSheet`). No optimistic UI; a 409 `ALREADY_IN_STATUS` / `INVALID_TRANSITION` just rereads the chat.
- **Pay.** Drawn disabled with "Payments are coming soon" while `orders.payments_enabled` (`GOCHA_PAYMENTS_ENABLED`, default false; `/api/meta` `payments.enabled`) is off. The one hook is `startOrderPayment` in `src/commerce/payment.ts`: on web (3-15) it opens Stripe's Payment Element in our sheet (`payment.web.ts`); native answers `unavailable` until the native sheet is approved (payments-stripe.md section 16). The client never marks anything paid. From `paid` on the card is the receipt (lines with prices, total, "Receipt · Order #N").
- **Realtime and push.** `moveOrder` / `moveReservation` call `CommerceCards::orderMoved` / `reservationMoved` after the audit: `ChatRealtime::messageUpdated` (after commit, per viewer) and `MessagePushService::commerceUpdated` to the other party only: the customer's move pushes the owner, the owner's the customer, a system move (expiry, payment) the customer, and the owner too when the order is paid. The push body is the status line only ("Order: Preparing"): no items, address or notes; mute, blocks, hidden and locked chats apply as for messages. A reservation's payment order updates the reservation's card and pushes only when it is paid.
- **Creating** (app): the business chat composer's bag button (customer, chat open) and Order / Book on the business page open `OrderSheet` (catalog products, options, then pickup or delivery address, pickup note, note) or `ReservationSheet` (service, date, time, party 1..50, note). Both send an idempotency key that is reused for a retry of the same request and renewed when the request changes. Totals in the sheet are for display; the server prices the order.
- **Order screens.** A realtime `message.created` / `message.updated` with an order or reservation card refreshes the 3-12 list while it is shown (`src/commerce/commerceEvents.ts`).
- Tests: `tests/Feature/CommerceCardTest.php` (flags per viewer and status, refused outside business chats, broadcast and push per transition, no leaks in push text, previews); `__tests__/commerce.test.ts` (cart totals and options, button routing, refund rule, confirm plan, reservation time, idempotency keys).
