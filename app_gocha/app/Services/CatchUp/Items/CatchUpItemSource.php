<?php

namespace App\Services\CatchUp\Items;

use App\Models\CatchUpBrief;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Where the "needs attention" / "follow up" items come from (4-05).
 * Chosen by `gocha.catch_up.item_source`. 4-05 reads them from the briefs
 * (BriefItemSource); 4-06 can provide its own detector without any change to
 * the response or the app. Whatever the source, CatchUpItemVisibility drops
 * every item whose message the reader can no longer see before it is shown.
 */
interface CatchUpItemSource
{
    /**
     * @param  Collection<int, CatchUpBrief>  $briefs  the reader's briefs, conversations loaded
     * @return list<CatchUpItem>
     */
    public function itemsFor(User $reader, Collection $briefs): array;
}
