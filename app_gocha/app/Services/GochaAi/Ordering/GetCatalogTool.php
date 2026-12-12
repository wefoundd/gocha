<?php

namespace App\Services\GochaAi\Ordering;

use App\Models\CatalogItem;
use App\Services\Ai\Tools\AiTool;
use App\Services\Ai\Tools\ToolContext;
use App\Services\Ai\Tools\ToolMode;
use App\Services\Ai\Tools\ToolResult;
use App\Services\Business\CatalogService;
use App\Support\CommerceText;

/**
 * `get_catalog` (4-09): read-only. The public catalog of one business the
 * person may buy from: available, not deleted items (CatalogService::
 * publicItems, the list behind GET /api/businesses/{id}/catalog), with the
 * prices of the database. A business that is not approved, is the person's
 * own, or is blocked answers `not_found`, like one that does not exist.
 *
 * It notes what it returned in OrderingTurn: a draft may only name items a
 * catalog call of the same turn showed.
 */
final class GetCatalogTool implements AiTool
{
    public const NAME = 'get_catalog';

    public function __construct(
        private readonly OrderingBusinesses $businesses,
        private readonly CatalogService $catalog,
        private readonly OrderingTurn $turn,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Get the catalog of one business: products the user can order and services they can book. Read-only. '
            .'businessId: an id search_businesses returned. '
            .'Each item has itemId, type (product or service), name, price, soldOut, durationMinutes for a service, '
            .'and option groups with valueId per choice. Prices come from the business; never change or invent them.';
    }

    public function mode(): string
    {
        return ToolMode::READ_ONLY;
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'businessId' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9_000_000_000_000],
            ],
            'required' => ['businessId'],
        ];
    }

    public function run(array $arguments, ToolContext $context): ToolResult
    {
        $business = $this->businesses->find($context->user, (int) $arguments['businessId']);
        if (! $business) {
            return ToolResult::failed('not_found');
        }

        $limit = max(1, min(50, (int) config('gocha.gocha_ai.ordering.catalog_items', 40)));
        $all = $this->catalog->publicItems($business);
        $items = $all->take($limit);

        $shown = [];
        foreach ($items as $item) {
            $shown[(int) $item->id] = (string) $item->type;
        }
        $this->turn->noteCatalog((int) $business->id, $shown);

        return ToolResult::data([
            'business' => ['businessId' => (int) $business->id, 'name' => (string) $business->name],
            'currency' => $items->first()?->currency,
            'items' => $items->map(fn (CatalogItem $item) => [
                'itemId' => (int) $item->id,
                'type' => (string) $item->type,
                'name' => (string) $item->name,
                'description' => $item->description !== null ? mb_substr((string) $item->description, 0, 120) : null,
                'price' => CommerceText::money((int) $item->price_minor, (string) $item->currency),
                'soldOut' => $item->isSoldOut(),
                'durationMinutes' => $item->duration_minutes !== null ? (int) $item->duration_minutes : null,
                'options' => $item->optionGroups->take(8)->map(fn ($group) => [
                    'group' => (string) $group->name,
                    'required' => (bool) $group->is_required,
                    'selection' => (string) $group->selection,
                    'values' => $group->values->take(20)->map(fn ($value) => [
                        'valueId' => (int) $value->id,
                        'name' => (string) $value->name,
                        'extra' => (int) $value->price_delta_minor !== 0
                            ? ((int) $value->price_delta_minor < 0 ? '-' : '+')
                                .CommerceText::money(abs((int) $value->price_delta_minor), (string) $item->currency)
                            : null,
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
            'more' => $all->count() > $items->count(),
        ]);
    }
}
