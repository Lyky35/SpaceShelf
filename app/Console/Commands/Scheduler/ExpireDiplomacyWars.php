<?php

namespace OGame\Console\Commands\Scheduler;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use OGame\Services\DiplomacyService;

#[Description('Reset diplomacy war states whose declared war window has expired')]
#[Signature('spaceshelf:scheduler:expire-diplomacy-wars')]
class ExpireDiplomacyWars extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(DiplomacyService $diplomacyService): int
    {
        $count = $diplomacyService->expireExpiredWars();

        if ($count > 0) {
            $this->info("Expired {$count} diplomacy war state(s) back to neutral.");
        }

        return 0;
    }
}
