<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use OGame\Bots\Personality;
use OGame\Factories\PlayerServiceFactory;
use OGame\Jobs\BotHeartbeatJob;
use OGame\Models\Bot;
use OGame\Models\Resources;
use OGame\Services\DirectiveService;
use OGame\Services\ObjectService;
use Tests\IsolatedAccountTestCase;

/**
 * The brain's research phase queues the first affordable + researchable
 * research in `bots.research.priority`, so the vanilla expansion chain
 * (impulse drive 3 -> espionage 4 -> astrophysics 1) must lead the list:
 * astrophysics alone opens colony slots and expedition gates. If the chain
 * is buried behind high-cap economy tech, bots stall single-planet empires.
 *
 * These tests pin both ends of the chain: a fresh bot rushes impulse drive,
 * and a researched astrophysics level immediately unlocks colony ship
 * queueing.
 */
class BotResearchUnlockTest extends IsolatedAccountTestCase
{
    /**
     * Assert that a freshly created bot with its impulse prerequisites
     * satisfies queues the impulse drive before stacking economy tech.
     */
    public function testFreshBotQueuesImpulseDriveFirst(): void
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'collector']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        // Impulse drive prerequisites: energy technology 1 + research lab 2.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 2);
        $player->setResearchLevel('energy_technology', 1);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        Bus::dispatchSync(new BotHeartbeatJob($bot->id));

        $queued = DB::table('research_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $impulseId = ObjectService::getResearchObjectByMachineName('impulse_drive')->id;
        $this->assertContains(
            $impulseId,
            $queued,
            'Brain did not queue the impulse drive although it was affordable and unresearched'
        );
    }

    /**
     * Assert that the bottom of the chain pays off: with astrophysics 1 the
     * bot has a free colony slot and queues a colony ship right away.
     */
    public function testAstrophysicsUnlocksColonyShipQueueing(): void
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'discoverer']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        $this->assertSame(1, $player->getMaxPlanetAmount(), 'Fresh bot should be colony-locked');

        // Skip the chain: the research levels plus the shipyard a colony ship
        // needs, plus the resources to build one. Astrophysics 4 because fresh
        // accounts start with two planets and the astrophysics object grants
        // round(level / 2) colony slots on top of the home world.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('shipyard')->id, 4);
        $player->setResearchLevel('impulse_drive', 3);
        $player->setResearchLevel('espionage_technology', 4);
        $player->setResearchLevel('astrophysics', 4);
        // Room for the mine/lab backlog the structure phase queues before it
        // reaches the unit phase (queued builds deduct immediately).
        $home->addResources(new Resources(5_000_000, 5_000_000, 2_000_000, 0));

        $this->assertGreaterThan($player->planets->planetCount(), $player->getMaxPlanetAmount());

        Bus::dispatchSync(new BotHeartbeatJob($bot->id));

        $queued = DB::table('unit_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $colonyShipId = ObjectService::getObjectByMachineName('colony_ship')->id;
        $this->assertContains(
            $colonyShipId,
            $queued,
            'Brain did not queue a colony ship although a colony slot was free and a shipyard was standing'
        );
    }

    /**
     * Research discipline: once any research line reaches level 5, the next
     * level needs research lab 6 territory, so the bot stops scheduling new
     * research and builds the lab up first. Solar plant 17 keeps the planet
     * off the power-shortage candidate filter so the lab candidate is visible.
     */
    public function testAnyResearchAtFiveParksTheLabBeforeMoreResearch(): void
    {
        config(['bots.recycle.corps_target' => 0]);

        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'collector']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        // Laser 5 puts the player over the discipline threshold; the lab sits
        // one level short of the floor it keeps.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 5);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 17);
        $player->setResearchLevel('laser_technology', 5);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        Bus::dispatchSync(new BotHeartbeatJob($bot->id));

        $queuedResearch = DB::table('research_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->count();
        $this->assertSame(0, $queuedResearch, 'No new research while the lab lags the discipline floor.');

        $queuedBuilds = DB::table('building_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $this->assertContains(
            ObjectService::getObjectByMachineName('research_lab')->id,
            $queuedBuilds,
            'A research line at level 5 must lift the research lab to 6 before more research is scheduled.'
        );
    }

    /**
     * The same discipline one tier up: any research line at level 7 keeps the
     * lab at 8, and no new research is scheduled while it lags.
     */
    public function testAnyResearchAtSevenParksTheLabAtEight(): void
    {
        config(['bots.recycle.corps_target' => 0]);

        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'collector']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 7);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 17);
        $player->setResearchLevel('combustion_drive', 7);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        Bus::dispatchSync(new BotHeartbeatJob($bot->id));

        $queuedResearch = DB::table('research_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->count();
        $this->assertSame(0, $queuedResearch, 'No new research while the lab lags the level-7 discipline floor.');

        $queuedBuilds = DB::table('building_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $this->assertContains(
            ObjectService::getObjectByMachineName('research_lab')->id,
            $queuedBuilds,
            'A research line at level 7 must lift the research lab to 8 before more research is scheduled.'
        );
    }

    /**
     * The pause is an errand, not a stall: once the lab meets the floor, the
     * research list leads again on the very next visit.
     */
    public function testLabFloorMetResumesTheResearchList(): void
    {
        config(['bots.recycle.corps_target' => 0]);

        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'collector']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        // Laser 5 with the lab already at 6: the floor is met, so the
        // expansion chain (impulse drive over energy 1) must be queued again.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 6);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 17);
        $player->setResearchLevel('laser_technology', 5);
        $player->setResearchLevel('energy_technology', 1);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        Bus::dispatchSync(new BotHeartbeatJob($bot->id));

        $queued = DB::table('research_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $this->assertNotEmpty($queued, 'Meeting the lab floor must resume the research list immediately.');
    }

    /**
     * The discipline floor paces the normal list, but it must not stall the
     * salvage corps: a prerequisite whose own lab requirement already stands
     * (shielding technology: lab 6) is researchable while the lab lags the
     * armor-driven floor of 8. The bot needs no lab upgrade to field its
     * recyclers — the prereq errand runs ahead of the floor.
     */
    public function testCorpsPrereqResearchesWhileTheDisciplineFloorBinds(): void
    {
        config(['bots.recycle.corps_target' => 2]);

        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'collector']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        // Combustion 7 lifts the discipline floor to 8 while the lab sits at
        // 6 — and the recycler's combustion prereq (6) stands, leaving
        // shielding the only missing research prereq. Energy 3 is shielding's
        // companion lab gate; the colony gates open the corps program. Solar
        // 17 keeps the planet off the power-shortage candidate filter.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 6);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 17);
        $player->setResearchLevel('combustion_drive', 7);
        $player->setResearchLevel('energy_technology', 3);
        $player->setResearchLevel('impulse_drive', 3);
        $player->setResearchLevel('espionage_technology', 4);
        $player->setResearchLevel('astrophysics', 1);
        $home->addResources(new Resources(5_000_000, 5_000_000, 2_000_000, 0));

        Bus::dispatchSync(new BotHeartbeatJob($bot->id));

        $queued = DB::table('research_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $this->assertContains(
            ObjectService::getResearchObjectByMachineName('shielding_technology')->id,
            $queued,
            'A corps prereq the lab already supports must research while the discipline floor binds.'
        );
    }

    /**
     * Infrastructure priority: once the power grid is sorted past the
     * configured solar level, the robot factory, shipyard and research lab
     * outrank the economy lines — the mines only get a slot once the trio is
     * standing.
     */
    public function testSortedPowerGridPrioritisesTheInfrastructureTrio(): void
    {
        config(['bots.recycle.corps_target' => 0]);

        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'collector']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        // Sorted power grid (solar past the configured infrastructure
        // threshold), 30 mine levels behind it, and the trio all below their
        // pacing targets: robot factory wants 3 (30/10), the shipyard trails
        // the robot factory — and stands on its robot factory 2 requirement —
        // the lab trails the pacing formula.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 18);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('metal_mine')->id, 15);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('crystal_mine')->id, 15);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('robot_factory')->id, 2);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('shipyard')->id, 0);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 0);
        $home->addResources(new Resources(5_000_000, 5_000_000, 2_000_000, 0));
        $home->update();

        Bus::dispatchSync(new BotHeartbeatJob($bot->id));

        $queued = DB::table('building_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $machineNames = array_map(
            fn (int $objectId): string => ObjectService::getObjectById($objectId)->machine_name,
            $queued
        );

        // The trio and nothing else: every candidate the visit queues must be
        // infrastructure. The economy line tops out around 207 with wobble,
        // the trio floor sits at 318, so a single mine in the queue would mean
        // the priority shift did not take. (Which of the three wins a slot is
        // wobble — each loop iteration redraws it, and levels stand still
        // until the queue finishes, so one visit can repeat a member.)
        $this->assertNotEmpty($queued, 'The sorted power grid must queue the infrastructure trio.');

        foreach ($machineNames as $machineName) {
            $this->assertContains(
                $machineName,
                ['robot_factory', 'shipyard', 'research_lab'],
                sprintf('Only infrastructure may hold a queue slot; "%s" is economy.', $machineName)
            );
        }

        foreach (['metal_mine', 'crystal_mine', 'deuterium_synthesizer'] as $mine) {
            $this->assertNotContains(
                ObjectService::getObjectByMachineName($mine)->id,
                $queued,
                sprintf('The economy (%s) drops to second priority behind the infrastructure trio.', $mine)
            );
        }
    }

    /**
     * Infrastructure maturity: once the trio — robot factory, shipyard and
     * research lab — all stand at the configured level, the shipyard errand
     * (robot factory above shipyard) loses its priority price and the
     * economy line takes the first queue slot instead. The demoted shipyard
     * falls below storage and the deuterium line and loses its slot entirely.
     */
    public function testMatureInfrastructureHandsTheFirstSlotToTheEconomy(): void
    {
        config(['bots.recycle.corps_target' => 0]);

        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'collector']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        // Mature trio (lab 9, robot factory 9, shipyard 9) with the robot
        // factory still above the shipyard, so the shipyard errand exists to
        // be demoted. Two bootstrapped mines keep the metal line furthest
        // under its share and top-scoring among the economy candidates.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 9);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('robot_factory')->id, 9);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('shipyard')->id, 9);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 17);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('metal_mine')->id, 1);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('crystal_mine')->id, 1);
        $home->addResources(new Resources(10_000_000, 10_000_000, 2_000_000, 0));
        $home->update();

        Bus::dispatchSync(new BotHeartbeatJob($bot->id));

        $queued = DB::table('building_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->orderBy('id')
            ->pluck('object_id')
            ->all();

        $this->assertNotEmpty($queued, 'The mature planet must keep building something.');
        $this->assertSame(
            ObjectService::getObjectByMachineName('metal_mine')->id,
            $queued[0],
            'A mature planet leads with its economy; the shipyard errand is no longer a priority build.'
        );
        $this->assertNotContains(
            ObjectService::getObjectByMachineName('shipyard')->id,
            $queued,
            'The demoted shipyard loses its queue slot to the economy and storage lines.'
        );
    }

    /**
     * The maturity gate's other side: one level short of maturity the trio
     * boost still binds, and the very same shipyard errand takes the first
     * queue slot over the economy.
     */
    public function testImmatureInfrastructureStillTakesTheFirstSlot(): void
    {
        config(['bots.recycle.corps_target' => 0]);

        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'collector']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        // Identical planet, but the shipyard sits at 8 — one level short of
        // the maturity level — while the robot factory stays above it.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 9);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('robot_factory')->id, 9);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('shipyard')->id, 8);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 17);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('metal_mine')->id, 1);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('crystal_mine')->id, 1);
        $home->addResources(new Resources(10_000_000, 10_000_000, 2_000_000, 0));
        $home->update();

        Bus::dispatchSync(new BotHeartbeatJob($bot->id));

        $queued = DB::table('building_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->orderBy('id')
            ->pluck('object_id')
            ->all();

        $this->assertSame(
            ObjectService::getObjectByMachineName('shipyard')->id,
            $queued[0],
            'One level short of maturity the shipyard errand still outranks the economy.'
        );
    }

    /**
     * Queued orders charge at queue time, so the phase order is the priority
     * order: on a mature planet the research claims the stockpile before the
     * economy structures do. The stockpile is set to exactly the impulse
     * drive price plus half a metal mine's price — enough for exactly one of
     * the two, never both — so whichever phase runs first is the one that
     * ends up in a queue.
     */
    public function testMaturePlanetRunsResearchBeforeTheEconomyStructures(): void
    {
        config([
            'bots.recycle.corps_target' => 0,
            // Keep the visit's spend down to research versus economy: the
            // cargo, fleet-mix and planetary-defense targets go to zero so
            // nothing else claims the stockpile ahead of the phases under
            // test.
            'bots.transport.small_cargo_target_per_planet' => 0,
            'bots.transport.large_cargo_target_home' => 0,
            'bots.transport.large_cargo_target_colony' => 0,
            'bots.military.unit_value_base' => 0,
            'bots.military.defense_unit_base' => 0,
        ]);

        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'general']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        /** @var PlayerServiceFactory $playerServiceFactory */
        $playerServiceFactory = resolve(PlayerServiceFactory::class);
        $player = $playerServiceFactory->make($bot->user_id, true);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        // Mature trio with the grid sorted, and energy tech 1 so the impulse
        // drive sits researchable at the front of the priority list.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 9);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('robot_factory')->id, 9);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('shipyard')->id, 9);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 17);
        $player->setResearchLevel('energy_technology', 1);

        // Claim the directive rewards the artificial levels completed before
        // the experiment starts: the brain claims them at visit time too, and
        // an uncontrolled grant mid-visit would break the exact-stockpile
        // arithmetic below. Day-1 starter aid stays locked.
        $directiveService = resolve(DirectiveService::class);
        foreach (array_keys($directiveService->getChapters()) as $chapterId) {
            $directiveService->claimAll($player, $chapterId);
            $directiveService->claimAll($player, $chapterId);
        }

        $impulse = ObjectService::getObjectRawPrice('impulse_drive', 1);
        $mine = ObjectService::getObjectRawPrice('metal_mine', 1);

        DB::table('planets')
            ->where('id', $home->getPlanetId())
            ->update([
                'metal' => (int) $impulse->metal->get() + intdiv((int) $mine->metal->get(), 2),
                'crystal' => (int) $impulse->crystal->get() + intdiv((int) $mine->crystal->get(), 2),
                'deuterium' => (int) $impulse->deuterium->get(),
            ]);

        Bus::dispatchSync(new BotHeartbeatJob($bot->id));

        $queuedResearch = DB::table('research_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $this->assertContains(
            ObjectService::getResearchObjectByMachineName('impulse_drive')->id,
            $queuedResearch,
            'Research claims the stockpile first on a mature planet.'
        );

        $queuedBuilds = DB::table('building_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $this->assertNotContains(
            ObjectService::getObjectByMachineName('metal_mine')->id,
            $queuedBuilds,
            'The economy structures wait for the fleet, defense and research spend.'
        );
    }

    /**
     * Assert that no personality cap can sink the expansion chain below its
     * object prerequisites: colony ships and astrophysics both require
     * impulse drive 3, astrophysics also requires espionage 4.
     */
    public function testResearchCapsKeepTheAstrophysicsChainReachable(): void
    {
        /** @var array<string, array<string, float>> $personalities */
        $personalities = config('bots.personalities');
        /** @var array<string, int> $caps */
        $caps = config('bots.research.caps');
        /** @var array<string, array{group: array<int, string>, trait: string}> $scaling */
        $scaling = config('bots.research.cap_scaling');

        /** @var array<string, int> $chainGates Machine name to required level. */
        $chainGates = ['impulse_drive' => 3, 'espionage_technology' => 4];

        foreach ($personalities as $profile => $traits) {
            $personality = new Personality(
                profile: (string) $profile,
                aggression: (float) $traits['aggression'],
                colonisationBias: (float) $traits['colonisation_bias'],
                militaryShare: (float) $traits['military_share'],
                defenseBias: (float) $traits['defense_bias'],
                researchDrive: (float) $traits['research_drive'],
            );

            foreach ($chainGates as $machineName => $requiredLevel) {
                $traitName = null;
                foreach ($scaling as $policy) {
                    if (in_array($machineName, $policy['group'], true)) {
                        $traitName = $policy['trait'];
                        break;
                    }
                }

                $this->assertNotNull(
                    $traitName,
                    sprintf('%s is not covered by bots.research.cap_scaling', $machineName)
                );

                $cap = $personality->scaledCap($caps[$machineName], (float) $personality->{$traitName});

                $this->assertGreaterThanOrEqual(
                    $requiredLevel,
                    $cap,
                    sprintf(
                        'profile "%s" caps %s at %d, below the expansion-chain prerequisite of %d',
                        $profile,
                        $machineName,
                        $cap,
                        $requiredLevel
                    )
                );
            }
        }
    }
}
