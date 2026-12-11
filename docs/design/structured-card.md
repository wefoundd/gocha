# Structured card (task 2-02, plan 6.2)

One payload shape and one app component for every interactive message: giveaway (`offer`), `poll`, `rsvp` today; `ride` (2-06), Rydit rides (2-12), `order` and `reservation` (3-11) next.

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
  "compact": false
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

The poster is not offered "Claim" on their own giveaway (the old `canClaim` flag still says true; the server still accepts it).

## 4. Actions

The app sends `POST /api/conversations/{id}/messages/{message}/act` with `action` = the action's (or choice's) `id`/`action` and `choice`, unchanged. Every action goes through `GroupPostService::act`, which locks the message row, checks the actor and the current state, and refuses stale taps (`ALREADY_TAKEN` 409, `CLOSED` 422, `FORBIDDEN` 403). The card is a hint, never a permission. The answer, and `message.updated` to every member (`docs/design/realtime.md`), carry the new per-viewer card.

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

- Server: `app/Services/Chat/Cards/` (`Card`, `CardPresenter`, `StructuredCardFactory`, `Offer|Poll|RsvpCardPresenter`), wired in `MessagePayloadFactory::cardPayload`.
- App: `src/components/ui/StructuredCard.tsx` (drawing), `structuredCardModel.ts` (parsing, mode, labels; unit tested in `__tests__/structuredCard.test.ts`), `src/i18n/cardStrings.ts`.
- The offer, poll and RSVP bubbles still use `components/chat/GroupPostCards.tsx`; moving them onto `StructuredCard` is 2-05.
