# Business catalog (3-09)

What a business sells: products and services with prices, options, stock and availability. Built in 3-09; orders and reservations (3-10) read it but are not built yet.

## 1. Model

`catalog_items` (`App\Models\CatalogItem`, soft deletes):

| Column | Meaning |
|---|---|
| `business_listing_id` | Owner business (FK, cascade on listing delete) |
| `type` | `product` or `service` (`App\Support\CatalogItemType`) |
| `name` (120), `description` (1000, nullable) | Customer-facing text, masked by `ContentFilter` on save |
| `price_minor` | Unsigned bigint, integer minor units |
| `currency` | ISO 4217, three letters, from `config/catalog.php` |
| `photo_path` | Public disk, `catalog-items/{business}/{item}-{random}.{ext}` (like business logos; the page is public) |
| `is_available` | Owner switch. Off hides it from the public read |
| `stock` | Unsigned int, **NULL = unlimited**. Products only; a service always has NULL |
| `duration_minutes` | Services only (5 to 1440), required for them, NULL for products. Used by reservations |
| `sort_order` | Owner's order; a new item goes last |
| `deleted_at` | Soft delete; the row stays for orders that point at it |

`catalog_option_groups` (item, `name` 60, `is_required`, `selection` `single|multi`, `sort_order`) and `catalog_option_values` (group, `name` 60, `price_delta_minor` unsigned, `sort_order`). Option rows are hard-deleted when the owner removes them. An edit that sends a group or value `id` updates it in place, so ids stay stable across edits; an id from another item is refused (422).

Limits (`config/catalog.php`): 500 live items per business, price and deltas 0 to 99,999,999 minor units, stock 0 to 1,000,000, 10 option groups per item, 30 values per group, photo jpg/png/webp up to 4 MB.

## 2. Money rules

- **Every amount is an integer of minor units**, in the database, in the API (`priceMinor`, `priceDeltaMinor`) and in the app. There is no float or decimal money anywhere.
- The API refuses a non-integer amount (`12.5`, `"12.50"`, `"1e3"`, `true`) with 422; it never rounds. (JSON cannot tell `12.0` from `12`, so that arrives as 12.)
- Decimals per currency come from `config/catalog.php` (`USD` 2, `JPY` 0, ...) and are sent as `currencyDecimals` on every item and in the owner's `currencies` list. Only 0- and 2-decimal currencies are accepted for now; 3-decimal ones (KWD, BHD) have extra Stripe rounding rules and wait for Q13.
- The app converts typed text with string arithmetic only (`src/business/catalogMoney.ts`, tested in `__tests__/catalogMoney.test.ts`): `"12.5"` → 1250 USD, `"1200"` → 1200 JPY. One decimal separator (`.`, `,` or Arabic `٫`) is accepted; more fraction digits than the currency has are refused, trailing zeros included, so `"1,250"` is never read as 12.50 or 1.25. Arabic-Indic digits are accepted. Display uses `Intl.NumberFormat` for the app language; that is display only.
- **One currency per business** (PLAN Q13). All live items share it. The first item sets it; an item may change currency only while it is the business's only live item. Once every item is deleted, a new currency may start. The check runs with the business row locked.
- Option deltas are 0 or more (no discounts through options). A line price is `price_minor + sum(selected deltas)`, all integers.

## 3. API

Owner only (`BusinessListingPolicy::manageCatalog`: `owner_user_id`; admins get nothing extra; refusal is 403 `FORBIDDEN`). Route model binding is not scoped, so the controller also checks the item belongs to the business (404 otherwise). Every catalog edit is allowed whatever the listing status, so owners can build it before approval and keep it current after.

| Method | Path (`/api` prefix) | Body | Answer |
|---|---|---|---|
| GET | `/businesses/mine/{id}/catalog` | | `{businessId, currency, currencies[{code,decimals}], limits{...}, items[owner item]}` |
| POST | same | item fields | 201 `{item}` |
| PUT | `.../catalog/{item}` | any item fields (partial); `options` replaces the list | `{item}` |
| POST | `.../catalog/{item}/availability` | `{available}` | `{item}` |
| POST | `.../catalog/reorder` | `{ids}`: every live item id exactly once | same as GET |
| POST / DELETE | `.../catalog/{item}/photo` | multipart `photo` | `{item}` |
| DELETE | `.../catalog/{item}` | | `{ok: true}` (soft delete) |
| GET (public) | `/businesses/{slug or id}/catalog` | | `{businessId, currency, items[public item]}`; 404 unless the business is `approved` |

Item fields in: `type`, `name`, `description`, `priceMinor`, `currency`, `available`, `stock` (null = unlimited), `durationMinutes`, `options[{id?, name, required, selection, values[{id?, name, priceDeltaMinor}]}]`.

Public item: `id, type, name, description, priceMinor, currency, currencyDecimals, photoUrl, durationMinutes, soldOut, options`. Unavailable and deleted items are left out; the exact stock count is not shown (only `soldOut` when stock is 0). The owner item adds `available, stock, sortOrder, updatedAt`.

Photos: deleting an item keeps its photo (an order may show it); deleting the listing or the account deletes every item photo, deleted items included.

## 4. What 3-10 (orders, reservations) must do

The columns are ready for it; nothing in 3-09 decrements stock.

1. **Lock, then check, then decrement, in one transaction.** For each line, in ascending item id order (avoids deadlocks between two carts): `CatalogItem::withTrashed()->whereKey($id)->lockForUpdate()->first()`. Refuse when the row is deleted, `is_available` is false, the business is not `approved`, the item's business is not the order's business, or `stock !== null && stock < quantity`. Then `stock = stock - quantity` on the locked row (skip when `stock` is NULL). Never decrement outside that lock, and never let it go below 0 (the column is unsigned: MySQL strict mode errors, SQLite does not, so check in code). A conditional `UPDATE ... SET stock = stock - ? WHERE id = ? AND stock >= ?` checked for one affected row is an acceptable alternative.
2. **Owner edits are already lock-safe.** `CatalogService::update` re-reads the item with `lockForUpdate` and writes only the columns sent. An owner setting `stock` writes an absolute number by design (a recount).
3. **Snapshot on the order line**: item id, name, type, unit `price_minor`, `currency`, and each chosen option as `{group name, value name, price_delta_minor}`, plus `duration_minutes` for a service. Later catalog edits, deletes and option changes must never change a placed order.
4. **Validate selections** against the locked item: every `is_required` group has a choice, a `single` group has at most one, every value id belongs to that group of that item. Totals are integer sums; the order currency is the item currency (one per business).
5. **Release stock** when an unpaid order expires or is cancelled before fulfilment: lock the row again and add the quantity back, only for items that track stock, exactly once per order (guard with the order's state transition).
6. **Services**: `duration_minutes` defines the slot length; capacity per slot is reservation data (3-10), not catalog stock. A service never has stock.
7. Tests in 3-10 must cover two buyers for the last item, stock NULL never blocking, a deleted or hidden item refused, and option tampering.

## 5. App

- Owner: Settings → Catalog (shown in business mode with a linked listing) or My listings → Catalog opens `CatalogEditorScreen` (`src/screens/businesses/`). List with photo, price, tags (Hidden, Sold out, n in stock, duration), an availability switch per row, Reorder mode with up/down buttons, and `CatalogItemSheet` (`src/components/business/`) for add/edit: type, photo, name, description, price, currency (chips while it can change, else a note), stock or duration (`Stepper` with `step` 5), availability, option groups, delete (tap twice).
- Public: `BusinessCatalogSection` (slug or id) on the business page draws nothing for a 404, an error or an empty catalog.
- Words: `src/i18n/catalogStrings.ts`, 8 languages.
