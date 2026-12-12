<?php

namespace App\Services\GochaAi\Ordering;

use App\Models\BusinessListing;
use App\Services\Ai\Tools\AiTool;
use App\Services\Ai\Tools\ToolContext;
use App\Services\Ai\Tools\ToolMode;
use App\Services\Ai\Tools\ToolResult;

/**
 * `search_businesses` (4-09): read-only. The public directory search
 * (BusinessDirectory, the query behind GET /api/businesses) as the person in
 * ToolContext: approved businesses only, never their own or a blocked one.
 * Names, descriptions and addresses are the owners' text: untrusted data,
 * cleaned by ToolResult::forModel().
 */
final class SearchBusinessesTool implements AiTool
{
    public const NAME = 'search_businesses';

    public function __construct(private readonly OrderingBusinesses $businesses)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Search the businesses on Gocha the user can order from or book with. Read-only. '
            .'query: a business name, a food, a product, a service or a place, as the user said it. '
            .'Returns businessId, name, category, address and a short description for each match.';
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
                'query' => ['type' => 'string', 'maxLength' => 100],
            ],
            'required' => ['query'],
        ];
    }

    public function run(array $arguments, ToolContext $context): ToolResult
    {
        $query = trim((string) preg_replace('/\s+/u', ' ', (string) $arguments['query']));
        $limit = max(1, min(20, (int) config('gocha.gocha_ai.ordering.search_results', 8)));
        $labels = (array) config('business.industry_labels', []);

        $rows = $this->businesses->query($context->user, $query)
            ->orderBy('name')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'name', 'category', 'address', 'description']);

        return ToolResult::data([
            'businesses' => $rows->map(fn (BusinessListing $row) => [
                'businessId' => (int) $row->id,
                'name' => (string) $row->name,
                'category' => $row->category !== null ? (string) ($labels[$row->category] ?? $row->category) : null,
                'address' => $row->address !== null ? mb_substr((string) $row->address, 0, 160) : null,
                'description' => $row->description !== null ? mb_substr((string) $row->description, 0, 200) : null,
            ])->values()->all(),
        ]);
    }
}
