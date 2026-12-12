<?php

namespace App\Console\Commands;

use App\Services\CatchUp\CatchUpBriefGenerator;
use App\Services\CatchUp\CatchUpOverviewGenerator;
use App\Support\CorrelationId;
use Illuminate\Console\Command;

class CatchUpGenerateCommand extends Command
{
    protected $signature = 'gocha:catch-up-generate';

    protected $description = 'Generate Catch Up briefs from recent conversation messages.';

    public function handle(CatchUpBriefGenerator $generator, CatchUpOverviewGenerator $overviews): int
    {
        $correlationId = CorrelationId::current();
        $written = $generator->generate($correlationId);
        $this->info('catch_up_briefs_written='.$written);

        // 4-05: the overall summaries, from the briefs just written. Pipeline flag only.
        if ($overviews->enabled()) {
            $this->info('catch_up_overviews_written='.$overviews->refreshDue($correlationId));
        }

        return self::SUCCESS;
    }
}
