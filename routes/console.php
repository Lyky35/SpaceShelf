<?php

use OGame\Console\Commands\Bots\BotDiplomacy;
use OGame\Console\Commands\Bots\BotPopulation;
use OGame\Console\Commands\Bots\TickBots;
use OGame\Console\Commands\Scheduler\AwardBestPictureWinner;
use OGame\Console\Commands\Scheduler\CleanupDestroyedPlanets;
use OGame\Console\Commands\Scheduler\CleanupWreckFields;
use OGame\Console\Commands\Scheduler\DarkMatterRegenerateCommand;
use OGame\Console\Commands\Scheduler\DeleteOldMessages;
use OGame\Console\Commands\Scheduler\ExpireDiplomacyWars;
use OGame\Console\Commands\Scheduler\GenerateAllianceHighscores;
use OGame\Console\Commands\Scheduler\GenerateHighscoreRanks;
use OGame\Console\Commands\Scheduler\GenerateHighscores;
use OGame\Console\Commands\Scheduler\ProcessOverdueMissions;
use OGame\Console\Commands\Scheduler\PurgeInactiveAccounts;
use OGame\Console\Commands\Scheduler\RecordScoreHistory;
use OGame\Console\Commands\Scheduler\ResetDebrisFields;
use OGame\Services\Auction\AuctionService;
use OGame\Services\ImportExport\ImportExportService;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

// SpaceShelf fork decision (best-effort, NOT documented upstream): the whole
// highscore pipeline is a vanilla-style daily snapshot — scores, alliance
// totals and ranks regenerate once a day at midnight, not every five minutes.
// The movement indicator on the leaderboard (prev_*_rank snapshot) therefore
// shows how far a player moved since the previous midnight. Order matters:
// alliance totals depend on player scores, ranks depend on both.
Schedule::command(GenerateHighscores::class)->dailyAt('00:00');
Schedule::command(GenerateAllianceHighscores::class)->dailyAt('00:00');
Schedule::command(GenerateHighscoreRanks::class)->dailyAt('00:00');

// Daily "Best Picture Of The Universe" draw (fork-original): one winner is
// drawn from the expedition super-nova photo entries, granted a random
// catalog item and announced in the public chat.
Schedule::command(AwardBestPictureWinner::class)->dailyAt('00:05')->withoutOverlapping();

// Auctioneer bidding/settlement and import/export cargo settlement run on a
// one-minute cadence (fork-original, best-effort). These are independent of
// the daily highscore snapshot above, which stays on its 00:00 cycle.
Schedule::call(fn () => app(AuctionService::class)->tick())
    ->name('auctioneer:tick')->everyMinute()->withoutOverlapping(5);
Schedule::call(fn () => app(ImportExportService::class)->settleExpired())
    ->name('import-export:claim')->everyMinute()->withoutOverlapping(5);

// Daily snapshot of scores and ship stats for the overview timeline charts
// One row per player per day, but refreshed every hour so today's graph
// point tracks live scores during the day instead of freezing at whatever
// state the 00:05 run happened to catch.
Schedule::command(RecordScoreHistory::class)->hourly()->withoutOverlapping();

// Reset empty debris fields weekly on Monday at 1:00 AM
Schedule::command(ResetDebrisFields::class)->weeklyOn(1, '1:00');

// Clean up wreck fields hourly
Schedule::command(CleanupWreckFields::class)->hourly()->withoutOverlapping();

// Delete messages once they have aged out of the seven-day retention window
Schedule::command(DeleteOldMessages::class)->hourly()->withoutOverlapping();

// Permanently delete destroyed planets/moons flagged for at least 24 hours (official 3:00 cycle)
Schedule::command(CleanupDestroyedPlanets::class)->dailyAt('03:00')->withoutOverlapping();

// Process Dark Matter regeneration every 5 minutes
Schedule::command(DarkMatterRegenerateCommand::class)->everyFiveMinutes()->withoutOverlapping();

// Reset diplomacy wars (fork-original 7-day declared wars) back to neutral.
Schedule::command(ExpireDiplomacyWars::class)->everyFiveMinutes()->withoutOverlapping();

// Safety-net mission sweeper (fork-original, best-effort, NOT documented
// upstream): fleet missions resolve lazily on the owner's next tick, so
// accounts that stop ticking (dormant players, bots on population hiatus)
// would otherwise leave fleets frozen past their arrival time. This sweeps
// missions overdue beyond the grace period through the same processing path
// a normal tick uses, including per-mission failure quarantine.
Schedule::command(ProcessOverdueMissions::class)->everyFiveMinutes()->withoutOverlapping();

// Dispatch bot player heartbeats; individual bots reschedule themselves with
// randomized gaps so activity is naturally smeared across the day. The short
// overlap lock lets a killed tick process recover within minutes instead of
// silencing every bot until the stale lock ages out.
Schedule::command(TickBots::class)->everyMinute()->withoutOverlapping(5);

// Bot population lifecycle: weekly-per-bot hiatus dice, permanent-account
// deletions and pool top-up. Daily so hiatuses end and expiries purge on
// time while the roll itself is staggered per bot. Runs after the 03:00
// destroyed-planet purge.
Schedule::command(BotPopulation::class)->dailyAt('04:00')->withoutOverlapping();

// Inactive account purge: permanently delete non-admin accounts with no
// login activity for the configured window (35 days by default, matching
// the bot deletion window). Bots are exempt — their lifecycle runs through
// BotPopulation. Runs after the 04:00 bot population pass.
Schedule::command(PurgeInactiveAccounts::class)->dailyAt('04:30')->withoutOverlapping();

// Bot diplomacy: groups alliance-less bots that share a war enemy and
// founds themed alliances around them (fork-original, see DIPLOMACY-PLAN D-7).
Schedule::command(BotDiplomacy::class)->everySixHours()->withoutOverlapping();
