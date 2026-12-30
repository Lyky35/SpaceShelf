<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use OGame\Factories\PlayerServiceFactory;
use OGame\Jobs\BotHeartbeatJob;
use OGame\Models\Bot;
use OGame\Services\DirectiveService;
use OGame\Services\ObjectService;
use Tests\IsolatedAccountTestCase;

/**
 * Discoverer bots build Pathfinders like the engine allows: shipyard 5 plus
 * the class's research requirements unlock the hull, and the class-ship block
 * queues it ahead of the cargo banks and the standing fleet draw so the
 * expedition loop — Dark Matter doubling and the position-16 debris salvage —
 * is never left waiting on a lottery.
 */
class BotDiscovererPathfinderTest extends IsolatedAccountTestCase
{
    /**
     * Create one Discoverer-class bot and return it.
     */
    private function createDiscovererBot(): Bot
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'discoverer']));

        return Bot::orderByDesc('id')->firstOrFail();
    }

    /**
     * Run exactly one heartbeat for the bot.
     */
    private function heartbeat(Bot $bot): void
    {
        Bus::dispatchSync(new BotHeartbeatJob($bot->id));
    }

    /**
     * The bot's home planet row (registration places it first).
     *
     * @return array{id: int, galaxy: int, system: int}
     */
    private function homePlanet(Bot $bot): array
    {
        /** @var array{id: int, galaxy: int, system: int} $row */
        $row = (array) DB::table('planets')
            ->where('user_id', $bot->user_id)
            ->orderBy('id')
            ->first(['id', 'galaxy', 'system']);

        return $row;
    }

    /**
     * Units of one machine queued (unprocessed) on a planet.
     */
    private function queuedCount(int $planetId, string $machineName): int
    {
        return (int) DB::table('unit_queues')
            ->where('planet_id', $planetId)
            ->where('object_id', ObjectService::getObjectByMachineName($machineName)->id)
            ->where('processed', 0)
            ->sum('object_amount');
    }

    /**
     * A Discoverer bot with the Pathfinder requirements but only enough
     * resources for the class ship queues the Pathfinder first: the cargo
     * banks and the fleet draw find the purse empty and stay silent.
     */
    public function testPathfinderQueuesAheadOfCargoBanksAndFleet(): void
    {
        // Lower the infrastructure maturity level to 5 so the robot factory /
        // shipyard / research lab trio counts as standing: play() then runs
        // research and units before the economy structures, and the stockpile
        // lands on the class ship intact instead of being pre-charged by the
        // structure phase. The lab sits one below the research-discipline
        // floor (combustion drive 6 keeps the lab at 6), so the research
        // phase idles deterministically.
        config(['bots.economy.infrastructure_maturity_level' => 5]);

        // The auction bid is a dice roll over the stockpile; silence it so the
        // budget arithmetic below stays exact.
        config(['bots.auctioneer.enabled' => false]);

        $bot = $this->createDiscovererBot();
        $home = $this->homePlanet($bot);

        // Shipyard 5 is the Pathfinder's yard requirement — below the old
        // blanket shipyard-6 class gate. The trio stands at the lowered
        // maturity level.
        DB::table('planets')->where('id', $home['id'])->update([
            'shipyard' => 5,
            'robot_factory' => 5,
            'research_lab' => 5,
        ]);

        DB::table('users_tech')->updateOrInsert(
            ['user_id' => $bot->user_id],
            [
                'combustion_drive' => 6,
                'shielding_technology' => 4,
                'hyperspace_technology' => 2,
            ],
        );

        // Claim the directive rewards the artificial levels completed before
        // the experiment starts: the brain claims them at visit time too, and
        // an uncontrolled grant mid-visit would break the exact-stockpile
        // arithmetic below. Day-1 starter aid stays locked.
        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);

        $directiveService = resolve(DirectiveService::class);
        foreach (array_keys($directiveService->getChapters()) as $chapterId) {
            $directiveService->claimAll($player, $chapterId);
            $directiveService->claimAll($player, $chapterId);
        }

        // The stockpile covers exactly one Pathfinder plus the 10% economy
        // reserve: the affordability gate keeps price / 0.9 per resource, so
        // 8000/15000/8000 needs 8889/16667/8889 — rounded up to 8900/16700/
        // 8900 for a clean margin. The class-ship block is the only order the
        // visit can pay: every other hull costs more metal than is left.
        DB::table('planets')->where('id', $home['id'])->update([
            'metal' => 8900,
            'crystal' => 16700,
            'deuterium' => 8900,
        ]);

        $this->heartbeat($bot);

        $this->assertGreaterThanOrEqual(
            1,
            $this->queuedCount($home['id'], 'pathfinder'),
            'The Discoverer bot did not queue a Pathfinder at shipyard 5.',
        );

        // The budget is gone once the Pathfinder is charged: nothing else
        // may queue on the home planet.
        foreach (['small_cargo', 'large_cargo', 'light_fighter', 'heavy_fighter', 'colony_ship', 'espionage_probe'] as $machine) {
            $this->assertSame(
                0,
                $this->queuedCount($home['id'], $machine),
                "Unexpected {$machine} order queued behind the Pathfinder.",
            );
        }
    }

    /**
     * The class ship waits for its own requirements: a Discoverer with the
     * research but only shipyard 4 queues no Pathfinder.
     */
    public function testPathfinderWaitsForShipyardRequirement(): void
    {
        $bot = $this->createDiscovererBot();
        $home = $this->homePlanet($bot);

        DB::table('planets')->where('id', $home['id'])->update([
            'shipyard' => 4,
            'metal' => 500000,
            'crystal' => 500000,
            'deuterium' => 500000,
        ]);

        DB::table('users_tech')->updateOrInsert(
            ['user_id' => $bot->user_id],
            [
                'combustion_drive' => 6,
                'shielding_technology' => 4,
                'hyperspace_technology' => 2,
            ],
        );

        $this->heartbeat($bot);

        $this->assertSame(0, $this->queuedCount($home['id'], 'pathfinder'));
    }

    /**
     * A Discoverer bot that owns Pathfinders hoovers the position-16
     * expedition debris with a recycle run: regular recyclers cannot touch
     * deep-space fields, only Pathfinders can harvest them.
     */
    public function testPathfindersSalvageDeepSpaceDebris(): void
    {
        $bot = $this->createDiscovererBot();
        $home = $this->homePlanet($bot);

        // Fifteen Pathfinders in harbour plus the stockpile to fuel the
        // round trip — the salvage run pays its deuterium out of the planet.
        DB::table('planets')->where('id', $home['id'])->update([
            'pathfinder' => 15,
            'metal' => 100000,
            'crystal' => 100000,
            'deuterium' => 100000,
        ]);

        // A stale field from earlier universe activity would shadow the
        // seeded one — clear the coordinate first so the harvest target is
        // the field under test.
        DB::table('debris_fields')
            ->where('galaxy', $home['galaxy'])
            ->where('system', $home['system'])
            ->where('planet', 16)
            ->delete();

        DB::table('debris_fields')->insert([
            'galaxy' => $home['galaxy'],
            'system' => $home['system'],
            'planet' => 16,
            'metal' => 10000,
            'crystal' => 5000,
            'deuterium' => 0,
        ]);

        $this->heartbeat($bot);

        $mission = DB::table('fleet_missions')
            ->where('user_id', $bot->user_id)
            ->where('mission_type', 8)
            ->where('position_to', 16)
            ->where('processed', 0)
            ->first();

        $this->assertNotNull($mission, 'No salvage run was dispatched to position 16.');
        $this->assertSame((int) $home['galaxy'], (int) $mission->galaxy_to);
        $this->assertSame((int) $home['system'], (int) $mission->system_to);
        $this->assertGreaterThan(0, (int) $mission->pathfinder);
    }
}
