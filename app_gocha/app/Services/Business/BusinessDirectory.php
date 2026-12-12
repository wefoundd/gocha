<?php

namespace App\Services\Business;

use App\Models\BusinessListing;
use App\Support\BusinessListingStatus;
use Illuminate\Database\Eloquent\Builder;

/**
 * The public directory query (3-01): approved listings only, so a draft, a
 * rejected, an unpublished or a suspended business is never in it. One place,
 * used by `GET /api/businesses` and by the AI ordering tool
 * `search_businesses` (4-09), so both find exactly the same businesses.
 */
final class BusinessDirectory
{
    /**
     * Approved listings matching `$search` (name, description, address or a
     * category label) and `$category` (an id from config/business.php).
     *
     * @return Builder<BusinessListing>
     */
    public function query(string $search = '', ?string $category = null): Builder
    {
        $search = trim($search);

        return BusinessListing::query()
            ->where('status', BusinessListingStatus::APPROVED)
            ->when($category, fn ($inner) => $inner->where('category', $category))
            ->when($search !== '', function ($inner) use ($search) {
                // `!` escapes LIKE wildcards the same way on MySQL and SQLite.
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
                $categoryMatches = $this->categoriesMatching($search);
                $inner->where(function ($match) use ($like, $categoryMatches) {
                    $match->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(description) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(address) LIKE ? ESCAPE '!'", [$like]);
                    if ($categoryMatches !== []) {
                        $match->orWhereIn('category', $categoryMatches);
                    }
                });
            });
    }

    /**
     * Category ids whose id or English label contains the search text, so
     * "coffee" finds cafes.
     *
     * @return list<string>
     */
    public function categoriesMatching(string $search): array
    {
        $needle = mb_strtolower($search);
        $labels = config('business.industry_labels', []);

        return collect(config('business.industries', []))
            ->filter(fn (string $id) => str_contains(str_replace('_', ' ', $id), $needle)
                || str_contains(mb_strtolower((string) ($labels[$id] ?? '')), $needle))
            ->values()
            ->all();
    }
}
