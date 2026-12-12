<?php

namespace App\Services\GochaAi\Ordering;

/**
 * What the ordering tools of one Gocha AI turn share (4-09): which catalogs
 * the model was shown, and how many drafts the turn and the hour still allow.
 * Built by our code before the first tool runs; the tools only read it and
 * note a catalog they returned. Nothing here comes from the model.
 */
final class OrderingTurn
{
    public const ONE_DRAFT_PER_TURN = 'one_draft_per_turn';

    public const HOURLY_LIMIT = 'draft_limit_reached';

    /** @var array<int, array<int, string>> business id => item id => type, as get_catalog returned them */
    private array $catalogs = [];

    /** @var list<array<string, mixed>> the drafts of this turn, as the app gets them */
    private array $drafts = [];

    public function __construct(private int $leftThisHour, private readonly int $perTurn)
    {
    }

    /**
     * @param  array<int, string>  $items  item id => type
     */
    public function noteCatalog(int $businessId, array $items): void
    {
        $this->catalogs[$businessId] = $items;
    }

    /** The type of an item get_catalog returned for this business in this turn, or null. */
    public function shownItemType(int $businessId, int $itemId): ?string
    {
        return $this->catalogs[$businessId][$itemId] ?? null;
    }

    public function sawCatalog(int $businessId): bool
    {
        return isset($this->catalogs[$businessId]);
    }

    /** Why no further draft may be made now, or null. */
    public function draftRefusal(): ?string
    {
        if (count($this->drafts) >= $this->perTurn) {
            return self::ONE_DRAFT_PER_TURN;
        }

        return $this->leftThisHour <= 0 ? self::HOURLY_LIMIT : null;
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    public function addDraft(array $draft): void
    {
        $this->drafts[] = $draft;
        $this->leftThisHour--;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function drafts(): array
    {
        return $this->drafts;
    }
}
