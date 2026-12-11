# Structured card (task 2-02, plan 6.2)

One payload shape and one app component for every interactive message: giveaway (`offer`), `poll`, `rsvp` today; `ride` (2-06), `order` and `reservation` (3-11); Rydit rides (2-12) next.

## 1. Payload

Messages of a type with a presenter carry `card` next to the old `post`. Other types have no `card` key.

```json
"card": {
  "version": 1, "type": "offer",
  "media": {"kind": "image", "url": "<signed url>"},
  "title": "Free accent chair", "body": "Great condition.",
  "rows": [{"icon": "location", "labelKey": "card.offer.pickup", "label": "Pickup", "text": "Woodmere"}],
  "choices": [], "choiceMode": "single",
  "primaryAction": {"id": "claim", "choice": null, "labelKey": "card.action.claim", "label": "Claim", "enabled": true, "style": "primary"},
  "secondaryAction": null,
  "statusBadge": null,
  "footnote": null,
  "compact": false,
  "extraActions": [],
  "subject": null
}
```

Every key is always present (null or empty when unused).

| Slot | Shape | Notes |
|---|---|---|
| `version` | int | Contract version the card needs (`Card::VERSION`). Raise only for a change old builds cannot draw. |
| `type` | string | The message type. |
| `media` | `{kind: "image", url}` or null | Signed URL (1A-16); the app refetches on a load error. |
| `title` | string | User content, shown as is. The only required slot. |
| `body` | string or null | User content (giveaway description). |
| `rows` | list, max 4 | `{icon, labelKey, label, text}`. Drawn "label · text". `icon` is a name: location, time, calendar, people, price, route, info. |
| `choices` | list | Poll options, RSVP answers: `{id, action, labelKey, label, count, selected, enabled}`. Tap = `act(action, id)`. |
| `choiceMode` | `single` or `multi` | Radio vs checkbox look only; the server enforces it. |
| `primaryAction`, `secondaryAction` | action or null | `{id, choice, labelKey, label, enabled, style}`; style `primary`, `secondary`, `destructive`. |
| `statusBadge` | `{key, labelKey, label, tone}` or null | tone `neutral`, `success`, `warning`, `danger`, `info`. |
| `footnote` | `{labelKey, label, params}` or null | One small line ("Claimed by {name}"). |
| `compact` | bool | The one-line done state (TAKEN, Completed, Cancelled): title + badge, footnote and one action on a second line. |
| `extraActions` | list of actions, max 3 | (3-11) More buttons under the two, all secondary (a started reservation: Mark completed, No-show, Cancel). Builds before 3-11 ignore it. |
| `subject` | object or null | (3-11) What a commerce card is about, for the app to route its buttons: `{kind, id, businessId, role, status, totalMinor, currency, currencyDecimals, startsAt, paymentOrderId, keepPaymentAllowed, paid}`. null on every other card. |

`body` and `choices` extend the 6.2 slot list: a giveaway needs its description and a poll can have 12 options, which do not fit in 4 rows.

## 2. Labels

Every word the server writes has a `labelKey` (an app i18n key, `src/i18n/cardStrings.ts`) and an English `label` with the params already filled in. The app shows its translation of the key when it has one (filling `{name}`/`{count}` from `params`), otherwise `label`. A new key therefore works in English on every build and gets translated when the app learns it. User content (`title`, `body`, row `text`, poll option labels) has `labelKey: null`.

## 3. Per-viewer rules

The server resolves every slot for the viewer; the app has no type rules. Presenters read the viewer flags that `GroupPostService::payload` already computes, so `card` and `post` can never disagree.

| Type | State | Poster | Member |
|---|---|---|---|
| offer | available | primary "Mark as taken" | primary "Claim" |
| offer | taken | compact TAKEN, secondary "Release", footnote "Claimed by X" (none if marked taken without a claimer) | claimer: compact, secondary "Unclaim", "You claimed this"; others: compact, no action, "Claimed by X" |
| poll | open | choices, secondary "Close poll" | choices (`selected` = this viewer's votes) |
| poll | closed | Closed badge, choices disabled, results stay (not compact) | same |
| rsvp | open | rows when/where, Going/Maybe/Can't go, secondary "Close RSVP" | same without close |
| rsvp | closed | Closed badge, choices disabled | same |
| ride | open | title "origin → destination", rows date / time / riders ("A, B, C +2"), footnote "N of M seats left", secondary "Close ride" | not in: primary "I'm in" (none when full: Full badge); in: You're in badge, secondary "Leave" |
| ride | closed | Closed badge, no action | same |

| order | awaiting payment | customer: Pay (disabled unless `orders.payments_enabled`, footnote "Payments are coming soon"), Cancel order | owner: Cancel order, footnote "Waiting for payment" |
| order | paid … ready / out for delivery | customer: receipt (lines with prices, "Receipt · Order #N"), no action | owner: the next fulfilment step (Accept order, Start preparing, Out for delivery / Ready for pickup, Mark delivered / Mark picked up) + Cancel order ("Decline order" at `paid`) |
| order | delivered, completed, refunded | receipt, no action | same |
| order | cancelled / expired | compact when never paid, else the receipt with "Refund requested" | same |
| reservation | requested | customer: Cancel booking, "Waiting for the business to confirm" (Pay first when the booking must be paid) | owner: Confirm (disabled until paid) + Decline, "Confirm or decline this request" |
| reservation | confirmed | customer: Cancel booking | owner: Cancel booking; once started also Mark completed, No-show (`extraActions`) |
| reservation | declined, cancelled | compact when unpaid | same |

Order and reservation cards (3-11) exist only in business chats; the role is customer or owner, a third person sees no actions. Their buttons do not go to `act`: the app sends them to the 3-10 order routes using `subject` (`docs/design/orders.md` section 11).

The poster is not offered "Claim" on their own giveaway (the old `canClaim` flag still says true; the server still accepts it).

## 4. Actions

The app sends `POST /api/conversations/{id}/messages/{message}/act`:

- a button: `action` = its `id`, plus `choice` when the button has one;
- a choice: `action` = its `action`, `choice` = its `id`, and `selected` = the opposite of the choice's `selected` (the state the viewer asked for).

Every action goes through `GroupPostService::act`, which locks the message row, checks the actor and the current state. The card is a hint, never a permission. The answer, and `message.updated` to every member (`docs/design/realtime.md`), carry the new per-viewer card.

**Stale taps (2-05).** A tap made from an out-of-date card is refused, or has no effect, never the reverse of what the card showed:

| Action | Refused when | Answer |
|---|---|---|
| `claim` | the offer is taken or closed by the poster (the claimer's own repeat is a no-op) | 409 `ALREADY_TAKEN` |
| `taken` | the offer is not `available` (claimed or already marked) | 409 `ALREADY_TAKEN` |
| `release` | the offer is not `taken` (already released or unclaimed) | 409 `NOT_TAKEN` |
| `unclaim` | a member who holds no claim | 422 `NOT_CLAIMER` |
| `vote` | the poll / RSVP is closed | 422 `CLOSED` |
| `close` | not the poster | 403 `FORBIDDEN` |
| `join` | the ride is closed / has no seat left (a rider's own repeat is a no-op) | 409 `CLOSED` / `RIDE_FULL` |
| `join` | the poster joins their own ride | 422 `OWN_RIDE` |
| `leave` | not on the ride / the ride is closed | 409 `NOT_JOINED` / `CLOSED` |
| `close` | a ride already closed | 409 `CLOSED` |
| `taken`, `release` | not the poster | 403 `FORBIDDEN` |

Ride seats (2-06): a join counts the `rider` responses under the message row lock, so two taps for the last seat give one seat and one `RIDE_FULL` (`tests/Feature/RidePostTest.php`).

Offer status: the stored `status`; an offer saved without one (early builds) is `taken` when its claims >= `quantity` (or the poster closed it), else `available`. `post.offer.status` and the card use the same rule.

Votes: with `selected: true` the choice ends up voted (already voted = no-op; single-choice polls and RSVPs move the vote); with `selected: false` it ends up not voted (not voted = no-op, other votes untouched). Without `selected` (shipped apps) a vote toggles, as before. A wrong-type `selected` is a 422.

The app shows no optimistic state: the pressed control shows a spinner and the others are disabled until the answer arrives; on an error it rereads the chat so the card shows the server's state.

## 5. Adding a type

1. Server: add the type to `MessageType` (and `interactive()` if it is a group post), its rules to `GroupPostService::act` under the row lock, and any new action ids to the `act` validation in `ConversationController::actOnMessage`.
2. Server: one presenter in `app/Services/Chat/Cards/` implementing `CardPresenter` (`type()`, `present($message, $viewer, $post)`), built only with the `Card::` helpers. Register it in `StructuredCardFactory`. A type with no legacy `post` (Rydit ride, order) receives `$post = []` and reads its own model.
3. Server: give the message a plain `text` (body), e.g. "Ride: JFK". Builds older than 2-02 draw unknown types as a text bubble with it.
4. Tests: the card per viewer and state, and the actions through `act` (`tests/Feature/StructuredCardTest.php`).
5. App: add the type to `KNOWN_CARD_TYPES` (`src/components/ui/structuredCardModel.ts`) and its label keys to `cardStrings.ts`. Nothing else: `MessageBubble` draws any message with a `card` that it has no bubble for.

## 6. Old apps and old posts

- **Shipped builds:** `post.offer|poll|rsvp` keep every field and value; `card` is extra. Pinned by `test_old_*_fields_are_unchanged` and the top-level key test in `StructuredCardTest`.
- **Builds with the card, newer server:** a card whose `type` is not in `KNOWN_CARD_TYPES` or whose `version` is above `SUPPORTED_CARD_VERSION` is drawn read-only: title + rows + "Update Gocha to respond" (`cardMode` = `fallback`).
- **Builds before 2-02, new type:** no `card` support; they show `text` as a plain bubble (step 3 above).
- **Posts created by old apps:** the card is built from the stored post at read time, so every post renders as a card in new builds. Metadata missing later keys (`locationKind`, `quantity`, `anonymous`, ...) gets defaults (`test_posts_saved_in_older_shapes_still_get_a_card`).
- **Missing or malformed `card`:** `parseStructuredCard` returns null and the message keeps its old drawing.

## 7. Files

- Server: `app/Services/Chat/Cards/` (`Card`, `CardPresenter`, `StructuredCardFactory`, `Offer|Poll|Rsvp|Ride|Order|ReservationCardPresenter`, `CommerceCardRole`), wired in `MessagePayloadFactory::cardPayload`.
- App: `src/components/ui/StructuredCard.tsx` (drawing), `structuredCardModel.ts` (parsing, mode, labels; unit tested in `__tests__/structuredCard.test.ts`), `src/i18n/cardStrings.ts` (order and reservation labels in `commerceStrings.ts`, which `cardString()` falls back to). Commerce cards: `src/components/commerce/CommerceCard.tsx`.
- Since 2-05 offer, poll and RSVP are drawn by `StructuredCard`. `components/chat/GroupPostCards.tsx` draws only a post with no `card` (cached from a server older than 2-02). Stale-tap rules: `tests/Feature/GroupPostStaleTapTest.php`.
