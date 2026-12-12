<?php

namespace App\Services\GochaAi\Ordering;

use App\Models\CatalogItem;
use App\Services\Ai\Tools\AiTool;
use App\Services\Ai\Tools\ToolContext;
use App\Services\Ai\Tools\ToolDraft;
use App\Services\Ai\Tools\ToolMode;
use App\Services\Ai\Tools\ToolResult;
use App\Support\CatalogCurrency;
use App\Support\CatalogItemType;
use Carbon\CarbonImmutable;

/**
 * `draft_reservation` (4-09): draft-only. The model names a business, one
 * service of its catalog, a date and a time as the user said them, a party
 * size and a note. It names no price and no user.
 *
 * Reservations have no draft state: a stored reservation is `requested`, and
 * the business sees it at once. So this draft is a proposal only. Nothing is
 * stored and no slot is held. The tool reads the service from the catalog
 * (name, duration and price are the database's), checks the turn may still
 * draft and that a `get_catalog` call of this turn showed the service, and
 * returns the proposal. The app opens the normal reservation sheet filled in
 * with it; the person sends the normal request, which checks the time, the
 * slot and everything else.
 *
 * The date and time are wall-clock values: the server does not know the
 * person's time zone, the app does, as for a reservation typed by hand.
 */
final class DraftReservationTool implements AiTool
{
    public const NAME = 'draft_reservation';

    public function __construct(
        private readonly OrderingBusinesses $businesses,
        private readonly OrderingTurn $turn,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Prepare a draft reservation for the user to review. It does not book or send anything: the user must send the request themselves. '
            .'Call get_catalog for the business first, in this turn. '
            .'itemId: a service from that catalog. date: YYYY-MM-DD. time: HH:MM, 24-hour, as the user said it (their local time). '
            .'partySize: how many people. note: a note for the business in the user\'s words, or null. One draft per turn.';
    }

    public function mode(): string
    {
        return ToolMode::DRAFT_ONLY;
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'businessId' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9_000_000_000_000],
                'itemId' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9_000_000_000_000],
                'date' => ['type' => 'string', 'maxLength' => 10],
                'time' => ['type' => 'string', 'maxLength' => 5],
                'partySize' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                'note' => ['type' => ['string', 'null'], 'maxLength' => 500],
            ],
            'required' => ['businessId', 'itemId', 'date', 'time', 'partySize', 'note'],
        ];
    }

    public function run(array $arguments, ToolContext $context): ToolResult
    {
        if ($refusal = $this->turn->draftRefusal()) {
            return ToolResult::failed($refusal);
        }

        $business = $this->businesses->find($context->user, (int) $arguments['businessId']);
        if (! $business) {
            return ToolResult::failed('not_found');
        }
        $businessId = (int) $business->id;
        if (! $this->turn->sawCatalog($businessId)) {
            return ToolResult::failed('catalog_not_read');
        }

        $itemId = (int) $arguments['itemId'];
        $type = $this->turn->shownItemType($businessId, $itemId);
        if ($type === null) {
            return ToolResult::failed('item_not_in_catalog');
        }
        if ($type !== CatalogItemType::SERVICE) {
            return ToolResult::failed('item_not_bookable');
        }
        $service = CatalogItem::query()
            ->whereKey($itemId)
            ->where('business_listing_id', $businessId)
            ->where('is_available', true)
            ->where('type', CatalogItemType::SERVICE)
            ->first();
        if (! $service || ! $service->duration_minutes) {
            return ToolResult::failed('item_unavailable');
        }

        $settings = (array) config('orders.reservations');
        if ((int) $arguments['partySize'] > (int) ($settings['max_party_size'] ?? 50)) {
            return ToolResult::failed('party_too_large');
        }

        $date = (string) $arguments['date'];
        $time = (string) $arguments['time'];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            return ToolResult::failed('invalid_time');
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');
        if ($day === false || $day->format('Y-m-d') !== $date) {
            return ToolResult::failed('invalid_time');
        }
        // Wall-clock values with no time zone: a day of slack either way. The real
        // request checks the exact moment.
        $today = CarbonImmutable::now('UTC')->startOfDay();
        if ($day->lt($today->subDay()) || $day->gt($today->addDays((int) ($settings['max_advance_days'] ?? 365) + 1))) {
            return ToolResult::failed('invalid_time');
        }

        $note = is_string($arguments['note']) ? trim($arguments['note']) : '';
        if (mb_strlen($note) > (int) config('orders.limits.note_max', 500)) {
            return ToolResult::failed('text_too_long');
        }

        return ToolResult::draft(new ToolDraft(ToolDraft::RESERVATION, [
            'businessId' => $businessId,
            'businessName' => (string) $business->name,
            'itemId' => (int) $service->id,
            'serviceName' => (string) $service->name,
            'durationMinutes' => (int) $service->duration_minutes,
            'priceMinor' => (int) $service->price_minor,
            'currency' => (string) $service->currency,
            'currencyDecimals' => CatalogCurrency::decimals((string) $service->currency),
            'date' => $date,
            'time' => $time,
            'partySize' => (int) $arguments['partySize'],
            'note' => $note !== '' ? $note : null,
        ]));
    }
}
