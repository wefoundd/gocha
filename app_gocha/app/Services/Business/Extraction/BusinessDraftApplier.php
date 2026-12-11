<?php

namespace App\Services\Business\Extraction;

use App\Models\BusinessDraft;
use App\Models\BusinessDraftUpload;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\User;
use App\Services\Business\BusinessListingService;
use App\Services\Business\CatalogService;
use App\Services\Media\PrivateMedia;
use App\Support\BusinessContact;
use App\Support\BusinessDraftStatus;
use App\Support\BusinessListingStatus;
use App\Support\CatalogItemRules;
use App\Support\OpeningHours;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Writes what the owner approved from an AI draft (3-05, for the 3-06
 * review screens). Nothing from a draft reaches the listing or the catalog
 * any other way.
 *
 * Owner only. One transaction with the draft row locked, so the same item
 * cannot be added twice. Each approved value, the draft's or the owner's
 * edit, is checked again: profile fields by the listing's rules, items by
 * the catalog API's own rules (CatalogItemRules) and then by
 * CatalogService::create (one currency per business, item cap, service
 * duration, option limits). One refusal rolls everything back.
 */
class BusinessDraftApplier
{
    public const PROFILE_FIELDS = ['category', 'description', 'phone', 'email', 'address', 'openingHours'];

    /** Item fields an owner may change while approving (the catalog API's fields). */
    private const ITEM_EDIT_FIELDS = ['type', 'name', 'description', 'priceMinor', 'currency', 'available', 'stock', 'durationMinutes', 'options'];

    public function __construct(
        private readonly CatalogService $catalog,
        private readonly PrivateMedia $media,
    ) {}

    /**
     * @param  array{
     *     fields?: list<string>,
     *     items?: list<string>,
     *     edits?: array{fields?: array<string, mixed>, items?: array<string, array<string, mixed>>},
     *     googlePlaceId?: string|null
     * }  $approval  `fields`: profile keys to write; `items`: draft item keys to add;
     *              `edits`: the owner's values in place of the draft's (same names);
     *              `googlePlaceId`: required with `address` (the owner picks the Google suggestion)
     * @return array{listing: BusinessListing, items: list<CatalogItem>, draft: BusinessDraft}
     *
     * @throws AuthorizationException when $owner is not the listing's owner
     * @throws ValidationException
     */
    public function apply(User $owner, BusinessDraft $draft, array $approval): array
    {
        $listing = BusinessListing::query()->findOrFail($draft->business_listing_id);
        if ((int) $listing->owner_user_id !== (int) $owner->id) {
            throw new AuthorizationException('Only the owner can approve this draft.');
        }

        $approval = Validator::make($approval, [
            'fields' => ['sometimes', 'array'],
            'fields.*' => ['string', 'distinct', Rule::in(self::PROFILE_FIELDS)],
            'items' => ['sometimes', 'array', 'max:'.(int) config('gocha.business_extraction.max_items', 150)],
            'items.*' => ['string', 'distinct', 'max:10'],
            'edits' => ['sometimes', 'array'],
            'edits.fields' => ['sometimes', 'array'],
            'edits.items' => ['sometimes', 'array'],
            'edits.items.*' => ['array'],
            'googlePlaceId' => ['sometimes', 'nullable', 'string', 'max:128'],
        ])->validate();
        $fields = array_values($approval['fields'] ?? []);
        $itemKeys = array_values($approval['items'] ?? []);
        if ($fields === [] && $itemKeys === []) {
            throw ValidationException::withMessages(['approval' => ['Choose at least one detail or item to add.']]);
        }

        $outcome = DB::transaction(function () use ($draft, $listing, $approval, $fields, $itemKeys) {
            $locked = BusinessDraft::query()->whereKey($draft->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== BusinessDraftStatus::DONE || ! is_array($locked->result)) {
                throw ValidationException::withMessages(['draft' => ['This draft is not ready.']]);
            }
            $result = $locked->result;

            // Profile and items are both checked before anything is refused, so
            // the owner sees every problem of the one approval at once (3-06).
            // Any error rolls back the whole transaction.
            $errors = [];
            if ($fields !== []) {
                try {
                    $listing = $this->applyProfile($listing, $result, $fields, (array) ($approval['edits']['fields'] ?? []), $approval['googlePlaceId'] ?? null);
                } catch (ValidationException $e) {
                    $errors = $e->errors();
                }
            }

            $created = [];
            if ($itemKeys !== []) {
                try {
                    $created = $this->applyItems($listing, $result, $itemKeys, (array) ($approval['edits']['items'] ?? []));
                } catch (ValidationException $e) {
                    $errors = array_merge($errors, $e->errors());
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            // Retention: once applied, the draft and the files it was made
            // from are deleted. The returned draft carries the final state.
            $uploads = BusinessDraftUpload::query()
                ->where('business_listing_id', $locked->business_listing_id)
                ->whereIn('id', array_map('intval', (array) ($locked->upload_ids ?? [])) ?: [0])
                ->get(['id', 'path']);
            BusinessDraftUpload::query()->whereIn('id', $uploads->pluck('id'))->delete();
            $locked->forceFill(['result' => $result, 'applied_at' => now()]);
            $locked->delete();

            return [
                'listing' => $listing->fresh(),
                'items' => $created,
                'draft' => $locked,
                'paths' => $uploads->pluck('path')->filter(fn ($path) => is_string($path) && BusinessDraftUpload::isUploadPath($path))->values()->all(),
            ];
        });

        // Files only after the commit: a rollback keeps them with their rows.
        if ($outcome['paths'] !== []) {
            $this->media->disk()->delete($outcome['paths']);
        }
        unset($outcome['paths']);

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $result  updated in place (status `applied`)
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $edits
     */
    private function applyProfile(BusinessListing $listing, array &$result, array $fields, array $edits, ?string $placeId): BusinessListing
    {
        $locked = BusinessListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
        // Same rule as the listing edit: a listing under review, live or suspended is not edited in place.
        if (in_array($locked->status, BusinessListingStatus::lockedForOwner(), true)) {
            throw ValidationException::withMessages([
                'listing' => [match ($locked->status) {
                    BusinessListingStatus::APPROVED => 'Approved listings are already live. Unpublish first to edit.',
                    BusinessListingStatus::SUSPENDED => BusinessListingService::SUSPENDED_MESSAGE,
                    default => 'This listing cannot be edited while it is under review.',
                }],
            ]);
        }

        $maxHours = (int) config('gocha.business_extraction.max_hours_entries', 21);
        $errors = [];
        $changes = [];
        foreach ($fields as $field) {
            $edited = array_key_exists($field, $edits);
            $value = $edited ? $edits[$field] : ($result['profile'][$field]['value'] ?? null);
            if ($value === null) {
                $errors["fields.{$field}"] = ['There is nothing to add for this detail.'];

                continue;
            }

            switch ($field) {
                case 'category':
                    if (! is_string($value) || ! in_array($value, (array) config('business.industries', []), true)) {
                        $errors['fields.category'] = ['Choose a category from the list.'];
                    } else {
                        $changes['category'] = $value;
                    }
                    break;
                case 'description':
                    if (! is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 2000) {
                        $errors['fields.description'] = ['The description must be 1 to 2000 characters.'];
                    } else {
                        $changes['description'] = trim($value);
                    }
                    break;
                case 'phone':
                    if (! BusinessContact::isPhone(is_string($value) ? trim($value) : $value)) {
                        $errors['fields.phone'] = ['Enter a phone number with 6 to 15 digits.'];
                    } else {
                        $changes['phone'] = trim($value);
                    }
                    break;
                case 'email':
                    if (! BusinessContact::isEmail(is_string($value) ? trim($value) : $value)) {
                        $errors['fields.email'] = ['Enter a valid email address.'];
                    } else {
                        $changes['email'] = trim($value);
                    }
                    break;
                case 'address':
                    if (! is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 255) {
                        $errors['fields.address'] = ['The address must be 1 to 255 characters.'];
                    } elseif (! is_string($placeId) || trim($placeId) === '') {
                        // As in the listing edit: an address is taken only with the Google suggestion the owner picked.
                        $errors['googlePlaceId'] = ['Select a suggested address from Google.'];
                    } else {
                        $changes['address'] = trim($value);
                        $changes['google_place_id'] = trim($placeId);
                        $changes['no_physical_address'] = false;
                    }
                    break;
                case 'openingHours':
                    if (! is_array($value) || $value === [] || ! OpeningHours::allValid($value, $maxHours)) {
                        $errors['fields.openingHours'] = ['Each opening time needs a day (mon to sun) and times as HH:MM, at most 3 a day.'];
                    } else {
                        $changes['opening_hours'] = OpeningHours::clean($value, $maxHours);
                    }
                    break;
            }

            if (! isset($errors["fields.{$field}"])) {
                $result['profile'][$field] = [
                    'value' => $result['profile'][$field]['value'] ?? null,
                    'status' => 'applied',
                    'source' => $result['profile'][$field]['source'] ?? 'owner',
                    'edited' => $edited,
                ];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $locked->forceFill($changes)->save();

        return $locked;
    }

    /**
     * Whether every amount the item takes from the draft (a price not
     * replaced by the owner, a non-zero surcharge in options not replaced by
     * the owner) was converted in $currency, the currency the item will be
     * created in.
     *
     * @param  array<string, mixed>  $item  the draft item
     * @param  array<string, mixed>  $edits  the owner's values for it
     */
    private function amountsMatchCurrency(array $item, array $edits, mixed $currency): bool
    {
        $usesDraftAmounts = (! array_key_exists('priceMinor', $edits) && ($item['priceMinor'] ?? null) !== null);
        if (! array_key_exists('options', $edits)) {
            foreach ((array) ($item['options'] ?? []) as $group) {
                foreach ((array) ($group['values'] ?? []) as $value) {
                    if (($value['priceDeltaMinor'] ?? 0) !== 0) {
                        $usesDraftAmounts = true;
                    }
                }
            }
        }

        return ! $usesDraftAmounts || (($item['currency'] ?? null) !== null && ($item['currency'] ?? null) === $currency);
    }

    /**
     * @param  array<string, mixed>  $result  updated in place (status `applied`, catalogItemId)
     * @param  list<string>  $keys
     * @param  array<string, array<string, mixed>>  $edits
     * @return list<CatalogItem>
     */
    private function applyItems(BusinessListing $listing, array &$result, array $keys, array $edits): array
    {
        $index = [];
        foreach ((array) ($result['items'] ?? []) as $position => $item) {
            $index[(string) ($item['key'] ?? '')] = $position;
        }
        $draftCurrency = $result['currency']['value'] ?? null;

        // Check every approved item first, so the owner sees all problems at once.
        $errors = [];
        $ready = [];
        foreach ($keys as $key) {
            if (! isset($index[$key])) {
                $errors["items.{$key}"] = ['This item is not in the draft.'];

                continue;
            }
            $item = $result['items'][$index[$key]];
            if (($item['catalogItemId'] ?? null) !== null) {
                $errors["items.{$key}"] = ['This item was already added to the catalog.'];

                continue;
            }

            $data = [
                'type' => $item['type'] ?? null,
                'name' => $item['name'] ?? null,
                'description' => $item['description'] ?? null,
                'priceMinor' => $item['priceMinor'] ?? null,
                'currency' => $draftCurrency,
                'durationMinutes' => $item['durationMinutes'] ?? null,
                'options' => $item['options'] ?? [],
            ];
            $itemEdits = (array) ($edits[$key] ?? []);
            foreach ($itemEdits as $field => $value) {
                if (in_array($field, self::ITEM_EDIT_FIELDS, true)) {
                    $data[$field] = $value;
                }
            }

            // Amounts taken from the draft must have been converted in the
            // currency the item is created in. Never fall back: an amount read
            // as yen is not a dollar amount.
            if (! $this->amountsMatchCurrency($item, $itemEdits, $data['currency'])) {
                $errors["items.{$key}.currency"] = ['The prices of this item were read in another currency. Type the price and surcharges again.'];

                continue;
            }

            $validator = Validator::make($data, CatalogItemRules::rules(false));
            if ($validator->fails()) {
                foreach ($validator->errors()->messages() as $field => $messages) {
                    $errors["items.{$key}.{$field}"] = $messages;
                }

                continue;
            }
            $ready[$key] = $validator->validated();
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $created = [];
        foreach ($ready as $key => $data) {
            try {
                // The catalog's own rules: one currency per business, item cap, type fields.
                $catalogItem = $this->catalog->create($listing, $data);
            } catch (ValidationException $e) {
                $prefixed = [];
                foreach ($e->errors() as $field => $messages) {
                    $prefixed["items.{$key}.{$field}"] = $messages;
                }
                throw ValidationException::withMessages($prefixed);
            }
            $position = $index[$key];
            $result['items'][$position]['status'] = 'applied';
            $result['items'][$position]['catalogItemId'] = (int) $catalogItem->id;
            $result['items'][$position]['edited'] = isset($edits[$key]) && $edits[$key] !== [];
            $created[] = $catalogItem;
        }

        return $created;
    }
}
