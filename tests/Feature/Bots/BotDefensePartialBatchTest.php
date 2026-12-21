<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use OGame\Bots\Brain\BotBrain;
use OGame\Bots\Brain\SnapshotBuilder;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\Bot;
use OGame\Models\Resources;
use OGame\Models\UnitQueue;
use OGame\Services\ObjectService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use Tests\IsolatedAccountTestCase;

/**
 * Partial defense orders: the tier ladder funds the strongest tier the purse
 * reaches — the full batch when it stretches that far, otherwise a partial
 * order of however many units it does — before dropping to a cheaper tier.
 * A crystal-poor bunker world should trickle heavy lasers instead of
 * stockpiling rocket launchers it will outgrow.
 */
class BotDefensePartialBatchTest extends IsolatedAccountTestCase
{
    /**
     * Create one collector bot with the errands that are not the subject
     * silenced: no habits (the fodder_first habit reverses the ladder), the
     * standing-fleet errand at zero share, and the defense floor at the
     * collector base so the bar maths are deterministic.
     */
    private function createBot(): Bot
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'collector']));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        $personality = $bot->personality;
        $personality['habits'] = [];
        $personality['defense_bias'] = (float) config('bots.personalities.collector.defense_bias');
        $personality['military_share'] = 0.0;
        $bot->personality = $personality;
        $bot->save();

        return $bot;
    }

    /**
     * Reload the bot's player service with fresh state.
     */
    private function reloadPlayer(Bot $bot): PlayerService
    {
        return resolve(PlayerServiceFactory::class)->make($bot->user_id, true);
    }

    /**
     * The bot's home planet (smallest planet id).
     */
    private function homePlanet(PlayerService $player): PlanetService
    {
        $home = null;
        foreach ($player->planets->allPlanets() as $planet) {
            if ($home === null || $planet->getPlanetId() < $home->getPlanetId()) {
                $home = $planet;
            }
        }

        $this->assertNotNull($home);

        return $home;
    }

    /**
     * Run the brain exactly once against the bot's current state, mirroring
     * the heartbeat's "login" step first.
     */
    private function playOnce(Bot $bot): void
    {
        $player = $this->reloadPlayer($bot);

        $player->update();
        foreach ($player->planets->allPlanets() as $planet) {
            $planet->update();
        }

        resolve(BotBrain::class)->play(
            resolve(SnapshotBuilder::class)->build($player),
            $bot->personalityObject(),
        );
    }

    /**
     * Set a building level directly (bypassing costs and requirements).
     */
    private function setLevel(PlanetService $planet, string $machineName, int $level): void
    {
        $planet->setObjectLevel(ObjectService::getObjectByMachineName($machineName)->id, $level);
    }

    /**
     * Units of the given machine pending in the planet's shipyard.
     */
    private function pendingUnits(PlanetService $planet, string $machineName): int
    {
        return (int) UnitQueue::where('planet_id', $planet->getPlanetId())
            ->where('object_id', ObjectService::getObjectByMachineName($machineName)->id)
            ->where('processed', 0)
            ->sum('object_amount');
    }

    /**
     * Pin the ladder conditions: the batch size is lifted to 100 so the
     * strong tiers' full batches stay out of reach while partial orders have
     * room to breathe, and the dice-driven errands (crawlers, probes) are
     * silenced so the purse only moves on the subject.
     */
    private function pinLadderConditions(): void
    {
        config()->set('bots.military.defense_batch_size', 100);
        config()->set('bots.harvest.crawler_build_chance', 0);
        config()->set('bots.war.spy.probe_build_chance', 0);
    }

    /**
     * Open the heavy laser gates (shipyard 4, laser 6, energy 3) on a planet
     * and leave the ion line locked, so the heavy laser is the strongest
     * tier in play and the light laser / rocket launcher the fall-through.
     */
    private function openHeavyLaserGates(PlanetService $planet, PlayerService $player): void
    {
        $this->setLevel($planet, 'shipyard', 4);
        $player->setResearchLevel('laser_technology', 6);
        $player->setResearchLevel('energy_technology', 3);
    }

    public function testPartialStrongTierOrderBeatsFullCheaperBatch(): void
    {
        $this->pinLadderConditions();

        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        $this->openHeavyLaserGates($home, $player);

        // A batch of 100 heavy lasers wants M600k — out of reach. The purse
        // funds dozens of them as one partial order; light lasers, whose full
        // batch of 100 would be affordable, must not claim the visit instead.
        $home->addResources(new Resources(400000, 300000, 200000, 0));

        $this->playOnce($bot);

        $heavy = $this->pendingUnits($home, 'heavy_laser');
        $this->assertGreaterThan(
            0,
            $heavy,
            'A partly-affordable strong tier must be ordered as a partial instead of being skipped.',
        );
        $this->assertLessThan(
            100,
            $heavy,
            'The order must stay a partial — the full batch is unaffordable.',
        );
        $this->assertSame(
            0,
            $this->pendingUnits($home, 'light_laser'),
            'The visit must not fall through to a cheaper tier once a partial strong order fits.',
        );
        $this->assertSame(0, $this->pendingUnits($home, 'rocket_launcher'));
    }

    public function testFullBatchStillPreferredWhenAffordable(): void
    {
        $this->pinLadderConditions();

        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        $this->openHeavyLaserGates($home, $player);

        // Deep pockets: the full batch of 100 heavy lasers (M600k C200k) is
        // affordable, so the partial path must not trim it.
        $home->addResources(new Resources(2000000, 2000000, 1000000, 0));

        $this->playOnce($bot);

        $this->assertSame(
            100,
            $this->pendingUnits($home, 'heavy_laser'),
            'An affordable full batch must ride unchanged.',
        );
    }

    public function testStrongTiersNoUnitAffordableFallThroughToCheaperPartial(): void
    {
        $this->pinLadderConditions();

        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        $this->openHeavyLaserGates($home, $player);
        $player->setResearchLevel('ion_technology', 4);

        // Metal-rich, crystal-poor: drain the seed crystal and top up metal
        // only. The login reward grant and the structures' share come and go
        // during the visit, but the purse never climbs near the crystal a
        // heavy laser (C2k) or ion cannon (C6k) needs once the reserve is
        // set aside — while light lasers (C500) stay reachable. The ladder
        // must fall past both strong tiers onto a partial light laser order
        // instead of stalling.
        $home->deductResources(new Resources(0, 500, 0, 0));
        $home->addResources(new Resources(10000, 0, 0, 0));

        $this->playOnce($bot);

        $light = $this->pendingUnits($home, 'light_laser');
        $this->assertGreaterThan(
            0,
            $light,
            'The ladder must fall through strong tiers no unit of can reach onto what the purse does fund.',
        );
        $this->assertLessThan(
            100,
            $light,
            'The funded order must stay a partial — the full batch is out of reach.',
        );
        $this->assertSame(0, $this->pendingUnits($home, 'ion_cannon'));
        $this->assertSame(0, $this->pendingUnits($home, 'heavy_laser'));
        $this->assertSame(0, $this->pendingUnits($home, 'rocket_launcher'));
    }

    public function testMoonGarrisonTakesPartialOrdersToo(): void
    {
        $this->pinLadderConditions();

        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        $moon = resolve(PlanetServiceFactory::class)->createMoonForPlanet($home, 150000, 100);

        // Facility line complete (lunar base 3, phalanx 1, robot 2) with the
        // yard at the heavy laser gate, heavy research open, no garrison yet:
        // the half-bar (108 at the pinned floor) is owed.
        $this->setLevel($moon, 'lunar_base', 3);
        $this->setLevel($moon, 'sensor_phalanx', 1);
        $this->setLevel($moon, 'robot_factory', 2);
        $this->setLevel($moon, 'shipyard', 4);
        $player->setResearchLevel('laser_technology', 6);
        $player->setResearchLevel('energy_technology', 3);

        // Same purse as the partial test: the full garrison batch of 100 is
        // out of reach, the partial heavy laser order is not.
        $moon->addResources(new Resources(400000, 300000, 200000, 0));

        $this->playOnce($bot);

        $this->assertGreaterThan(
            0,
            $this->pendingUnits($moon, 'heavy_laser'),
            'The moon garrison ladder must take partial orders like the planetary one.',
        );
        $this->assertSame(0, $this->pendingUnits($moon, 'rocket_launcher'));
    }
}
