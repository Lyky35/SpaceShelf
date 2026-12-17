<?php

namespace OGame\Console\Commands\Scheduler;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\EspionageReport;
use OGame\Models\Message;
use OGame\Models\User;
use OGame\Services\AllianceService;
use Throwable;

/**
 * Permanently deletes non-admin accounts with no login activity for the
 * configured inactivity window (35 days by default — the same window the
 * bot population lifecycle uses for permanently retired bots). Accounts
 * that never logged in are measured from their registration date.
 *
 * Exemptions: admin-role accounts, and bot accounts (users with a bots row)
 * — bots never load the game UI, and their lifecycle (hiatus, permanent
 * retirement, pool top-up) is owned by BotPopulation.
 *
 * Deletion mirrors BotRetirementService: founder alliances are handed off
 * first (the alliances row cascades off founder_user_id), then espionage
 * reports ABOUT the account and the messages pinning them must go before
 * PlayerService::delete() can drop the user row (RESTRICT foreign keys).
 */
#[Description('Deletes non-admin accounts with no login activity for the configured inactivity window (35 days by default).')]
#[Signature('spaceshelf:scheduler:purge-inactive-accounts')]
class PurgeInactiveAccounts extends Command
{
    public function __construct(
        private PlayerServiceFactory $playerServiceFactory,
        private AllianceService $allianceService,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $days = (int) config('accounts.inactive_delete_days', 35);
        $cutoff = now()->subDays($days);

        $staleUsers = User::query()
            // Bots run their own lifecycle; their web `time` only moves when
            // heartbeats touch it and can sit stale for weeks during hiatus.
            ->whereDoesntHave('bot')
            // Admin accounts are exempt.
            ->whereDoesntHave('roles', fn ($roles) => $roles->where('name', 'admin'))
            // Last web activity older than the window; accounts that never
            // logged in (empty `time`) fall back to their registration date.
            ->where(function ($query) use ($cutoff): void {
                $query->where('time', '<', (string) $cutoff->timestamp)
                    ->orWhere(function ($neverActive) use ($cutoff): void {
                        $neverActive
                            ->where(fn ($q) => $q->whereNull('time')->orWhere('time', '=', ''))
                            ->where('created_at', '<', $cutoff);
                    });
            })
            ->orderBy('id')
            ->get();

        $deleted = 0;
        $failed = 0;

        foreach ($staleUsers as $user) {
            if ($this->purgeUser($user)) {
                $deleted++;
            } else {
                $failed++;
            }
        }

        $this->info("Purged {$deleted} account(s) inactive for more than {$days} days.");

        if ($failed > 0) {
            $this->error("{$failed} account(s) failed to purge; see the log.");
        }

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Delete one stale account, closing the same two foreign-key gaps as
     * bot retirement before handing the bulk to PlayerService::delete().
     *
     * @param User $user
     * @return bool Whether the account was fully deleted.
     */
    private function purgeUser(User $user): bool
    {
        $userId = (int) $user->id;
        $player = $this->playerServiceFactory->make($userId, true);

        try {
            $this->allianceService->handOffFounderAlliances($userId);

            $reportIds = EspionageReport::where('planet_user_id', $userId)->pluck('id');

            if ($reportIds->isNotEmpty()) {
                Message::whereIn('espionage_report_id', $reportIds)->delete();
                EspionageReport::whereIn('id', $reportIds)->delete();
            }

            $player->delete();

            Log::info(sprintf('SpaceShelf account purge: user %d deleted after inactivity window.', $userId));

            return true;
        } catch (Throwable $e) {
            Log::error(sprintf('SpaceShelf account purge failed for user %d: %s', $userId, $e->getMessage()));

            return false;
        }
    }
}
