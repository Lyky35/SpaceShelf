<?php

namespace OGame\Console\Commands\Bots;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use OGame\Bots\BotAllianceService;

#[Description('Found alliances for bot groups that share a war enemy (fork-original diplomacy)')]
#[Signature('spaceshelf:bot:diplomacy')]
class BotDiplomacy extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(BotAllianceService $botAllianceService): int
    {
        if (!config('bots.enabled', true)) {
            $this->info('Bots are disabled; skipping the bot diplomacy pass.');

            return 0;
        }

        $result = $botAllianceService->runFoundingPass();

        if ($result['alliances'] > 0) {
            $this->info(sprintf(
                'Bot diplomacy: founded %d alliance(s), enrolled %d bot(s).',
                $result['alliances'],
                $result['members']
            ));
        } else {
            $this->info('Bot diplomacy: nothing to found this cycle.');
        }

        return 0;
    }
}
