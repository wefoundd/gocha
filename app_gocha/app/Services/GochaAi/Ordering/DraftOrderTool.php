<?php

namespace App\Services\GochaAi\Ordering;

use App\Services\Ai\Tools\AiTool;
use App\Services\Ai\Tools\ToolContext;
use App\Services\Ai\Tools\ToolDraft;
use App\Services\Ai\Tools\ToolMode;
use App\Services\Ai\Tools\ToolResult;
use App\Support\CatalogItemType;
use App\Support\FulfilmentType;

/**
 * `draft_order` (4-09): draft-only. The model names a business, item ids,
 * quantities and option value ids, how the order is handed over, and the
 * address and note in the user's words. It names no price, no total and no
 * user: there is no argument for them.
 *
 * The tool writes nothing (it runs inside ToolSideEffectGuard). It checks,
 * read-only, that the turn may still draft, that the person may buy from the
 * business, and that every item is a product a `get_catalog` call of this
 * turn showed for that business, and returns the request as a ToolDraft.
 * OrderDraftWriter then stores it as an order in `draft` through
 * CommerceService::placeOrder, which checks everything again under its locks
 * and takes every price from the catalog rows.
 */
final class DraftOrderTool implements AiTool
{
    public const NAME = 'draft_order';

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
        return 'Prepare a draft order for the user to review. It does not place, send or pay anything: the user must tap to place it and pays themselves. '
            .'Call get_catalog for the business first, in this turn. '
            .'lines: itemId and quantity of products from that catalog, with optionValueIds for chosen options ([] when none). '
            .'fulfilment: pickup or delivery. address: the delivery address in the user\'s words, or null for pickup. '
            .'note: a note for the business in the user\'s words, or null. Only what the user asked for. One draft per turn.';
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
                'lines' => [
                    'type' => 'array',
                    'maxItems' => 20,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'itemId' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9_000_000_000_000],
                            'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 99],
                            'optionValueIds' => [
                                'type' => 'array',
                                'maxItems' => 20,
                                'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9_000_000_000_000],
                            ],
                        ],
                        'required' => ['itemId', 'quantity', 'optionValueIds'],
                    ],
                ],
                'fulfilment' => ['type' => 'string', 'enum' => [FulfilmentType::PICKUP, FulfilmentType::DELIVERY]],
                'address' => ['type' => ['string', 'null'], 'maxLength' => 300],
                'note' => ['type' => ['string', 'null'], 'maxLength' => 500],
            ],
            'required' => ['businessId', 'lines', 'fulfilment', 'address', 'note'],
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

        $limits = (array) config('orders.limits');
        $lines = [];
        foreach ((array) $arguments['lines'] as $line) {
            $itemId = (int) $line['itemId'];
            $type = $this->turn->shownItemType($businessId, $itemId);
            if ($type === null) {
                return ToolResult::failed('item_not_in_catalog');
            }
            if ($type !== CatalogItemType::PRODUCT) {
                return ToolResult::failed('item_not_orderable');
            }
            if ((int) $line['quantity'] > (int) ($limits['max_quantity'] ?? 99)) {
                return ToolResult::failed('quantity_too_large');
            }
            $lines[] = [
                'itemId' => $itemId,
                'quantity' => (int) $line['quantity'],
                'options' => array_values(array_map('intval', (array) $line['optionValueIds'])),
            ];
        }
        if ($lines === []) {
            return ToolResult::failed('no_items');
        }

        $delivery = $arguments['fulfilment'] === FulfilmentType::DELIVERY;
        $address = is_string($arguments['address']) ? trim($arguments['address']) : '';
        if ($delivery && $address === '') {
            return ToolResult::failed('address_needed');
        }
        $note = is_string($arguments['note']) ? trim($arguments['note']) : '';
        if (mb_strlen($address) > (int) ($limits['address_max'] ?? 300) || mb_strlen($note) > (int) ($limits['note_max'] ?? 500)) {
            return ToolResult::failed('text_too_long');
        }

        return ToolResult::draft(new ToolDraft(ToolDraft::ORDER, [
            'businessId' => $businessId,
            'fulfilment' => $delivery ? FulfilmentType::DELIVERY : FulfilmentType::PICKUP,
            'address' => $delivery ? $address : null,
            'note' => $note !== '' ? $note : null,
            'lines' => $lines,
        ]));
    }
}
