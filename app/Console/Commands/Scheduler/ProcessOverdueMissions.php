<?php

namespace OGame\Console\Commands\Scheduler;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\FleetMission;
use Throwable;

/**
 * Safety-net sweeper for overdue fleet missions (fork-original, best-effort,
 * NOT documented upstream).
 *
 * Fleet missions normally resolve lazily: they are only processed when the
 * owning account "ticks" — a human pageview or a bot heartbeat — via
 * PlayerService::updateFleetMissions(). An account that stops ticking (a
 * player who never logs back in, a bot on population hiatus) therefore leaves
 * its in-flight fleets frozen past their arrival time, sometimes for weeks.
 *
 * This command closes that gap: it finds missions that are overdue beyond a
 * grace period and runs the exact same processing path the owner's own tick
 * would (row locks, savepoint isolation and the failure quarantine all come
 * from PlayerService::updateFleetMissions()). The grace period keeps the
 * sweeper from racing the normal lazy processing — freshly arrived missions
 * belong to the owner's next tick; only genuinely stale ones are swept here.
 *
 * Note: a swept mission resolves against current state, which may be days
 * older than its arrival (e.g. an espionage report shows today's defenses).
 * That is the same behaviour as any late tick and is preferred over leaving
 * the fleet in limbo.
 */
#[Description('Process fleet missions overdue beyond the grace period, without waiting for the owner to tick')]
#[Signature('spaceshelf:scheduler:process-overdue-missions')]
class ProcessOverdueMissions extends Command
{
    /**
     * Missions must be overdue by at least this many seconds before the
     * sweeper touches them, so it never competes with the owner's own lazy
     * processing of freshly arrived missions.
     */
    private const GRACE_SECONDS = 900;

    /**
     * Upper bound on accounts swept per run, so one sweep with a large backlog
     * cannot run forever. Accounts are picked oldest-overdue first.
     */
    private const MAX_ACCOUNTS_PER_RUN = 50;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $cutoff = now()->subSeconds(self::GRACE_SECONDS)->getTimestamp();

        // Accounts with at least one overdue mission, oldest arrival first.
        $accountIds = $this->overdueMissionsQuery($cutoff)
            ->groupBy('user_id')
            ->orderByRaw('MIN(time_arrival) ASC')
            ->limit(self::MAX_ACCOUNTS_PER_RUN)
            ->pluck('user_id');

        if ($accountIds->isEmpty()) {
            return self::SUCCESS;
        }

        $overdueBefore = $this->overdueMissionsQuery($cutoff)->count();

        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $sweptAccounts = 0;

        foreach ($accountIds as $accountId) {
            try {
                // Reload the player from the database: the sweeper may run
                // long after the missions were dispatched, and the mission
                // processing must work on fresh planet/resource state.
                $playerService = $playerServiceFactory->make((int) $accountId, true);
                $playerService->updateFleetMissions();
                $sweptAccounts++;
            } catch (Throwable $e) {
                // A single broken account must not stop the sweep; the per-
                // mission quarantine inside updateFleetMissions() keeps
                // deterministic failures from being retried forever.
                Log::error('SpaceShelf mission sweeper: account ' . $accountId . ' failed: ' . $e->getMessage(), [
                    'exception' => $e,
                ]);
                $this->error('Account ' . $accountId . ': ' . $e->getMessage());
            }
        }

        $overdueAfter = $this->overdueMissionsQuery($cutoff)->count();

        // Clamped at zero: while the sweep runs, other missions may newly
        // cross the grace boundary, which would otherwise skew the delta.
        $resolved = max(0, $overdueBefore - $overdueAfter);

        $this->info(sprintf(
            'Swept %d overdue fleet missions across %d of %d accounts: %d resolved, %d still pending.',
            $overdueBefore,
            $sweptAccounts,
            $accountIds->count(),
            $resolved,
            $overdueAfter
        ));

        return self::SUCCESS;
    }

    /**
     * Base query for missions the sweeper considers stale.
     *
     * Mirrors the readiness rule of FleetMissionService::updateMission():
     * a mission is due at time_arrival plus its holding time, except for
     * ACS Defend outbounds (type 5 without parent), whose time_arrival
     * already includes the hold. Rows without an origin planet are seeder
     * artifacts that can never resolve, so they are excluded.
     *
     * @param int $cutoff Unix timestamp: due at or before this moment.
     * @return Builder<FleetMission>
     */
    private function overdueMissionsQuery(int $cutoff): Builder
    {
        return FleetMission::query()
            ->where('processed', 0)
            ->where('canceled', 0)
            ->whereNotNull('planet_id_from')
            ->whereRaw(
                'time_arrival + (CASE WHEN mission_type = 5 AND parent_id IS NULL THEN 0 ELSE COALESCE(time_holding, 0) END) <= ?',
                [$cutoff]
            );
    }
}
