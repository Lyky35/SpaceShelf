<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use OGame\Bots\Brain\BotBrain;
use OGame\Bots\Brain\SnapshotBuilder;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\Bot;
use OGame\Models\Enums\PlanetType;
use OGame\Models\EspionageReport;
use OGame\Models\FleetMission;
use OGame\Models\Highscore;
use OGame\Models\Message;
use OGame\Models\Planet;
use OGame\Models\Resources;
use OGame\Models\UnitQueue;
use OGame\Models\User;
use OGame\Models\UserTech;
use OGame\Services\ObjectService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use Tests\IsolatedAccountTestCase;

/**
 * Phase-3 war policy (docs/BOT-AI-PLAN.md §5): espionage scouting loop,
 * simulated loot raids with cooldowns and human leaderboard protection, and
 * fleet saving under incoming attack. Asserted on dispatched fleet-mission
 * rows only — combat is RNG, so outcomes are never hardcoded (AGENTS.md).
 */
class BotWarAITest extends IsolatedAccountTestCase
{
    /**
     * The human-mistake dice (forgetful spy visits, random probe sizing,
     * fuzzy refresh deadlines, score-biased scan order, overconfident
     * raids, aged-intel misreads) must not silently perturb the textbook
     * behaviour the suite's baseline tests assert. The mistake-specific
     * tests opt their dice back in per test.
     *
     * The salvage-first raid gate (bots.war.salvage_first) is pinned off
     * here too: these baseline raid tests assume the raid loop runs un
     * gated. The gate tests opt it back in per test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bots.war.spy.forget_chance' => 0.0,
            'bots.war.spy.activity' => [
                'collector' => 1.0,
                'general' => 1.0,
                'discoverer' => 1.0,
            ],
            'bots.war.spy.probe_choices' => [2 => 100],
            'bots.war.spy.probe_build_chance' => 0.0,
            'bots.war.spy.ttl_jitter' => 0.0,
            'bots.war.spy.scan_score_bias' => false,
            'bots.war.attack.gamble_chance' => 0.0,
            'bots.war.attack.intel_drift' => 0.0,
            'bots.war.salvage_first.enabled' => false,
        ]);
    }

    /**
     * Create one bot with the given profile and return it.
     */
    private function createBot(string $profile): Bot
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => $profile]));

        return Bot::orderByDesc('id')->firstOrFail();
    }

    /**
     * Reload the bot's player service with fresh state.
     */
    private function reloadPlayer(Bot $bot): PlayerService
    {
        return resolve(PlayerServiceFactory::class)->make($bot->user_id, true);
    }

    /**
     * Run the brain exactly once against the bot's current state, mirroring
     * the heartbeat's "login" step first.
     */
    private function playOnce(Bot $bot): int
    {
        $player = $this->reloadPlayer($bot);

        $player->update();
        foreach ($player->planets->allPlanets() as $planet) {
            $planet->update();
        }

        return resolve(BotBrain::class)->play(
            resolve(SnapshotBuilder::class)->build($player),
            $bot->personalityObject(),
        );
    }

    /**
     * The bot's (only) home planet.
     */
    private function homePlanet(PlayerService $player): PlanetService
    {
        $home = null;
        foreach ($player->planets->allPlanets() as $planet) {
            if ($home === null || $planet->getPlanetId() < $home->getPlanetId()) {
                $home = $planet;
            }
        }

        if ($home === null) {
            $this->fail('Player has no planets to pick a home from.');
        }

        return $home;
    }

    /**
     * The bot's non-home colony (bots spawn with a second planet).
     */
    private function secondPlanet(PlayerService $player): PlanetService
    {
        $home = $this->homePlanet($player);

        foreach ($player->planets->allPlanets() as $planet) {
            if ($planet->getPlanetId() !== $home->getPlanetId()) {
                return $planet;
            }
        }

        $this->fail('Bot has no second planet to use as a colony.');
    }

    /**
     * Create a foreign player whose planet sits at a free position in the
     * bot's home system, so the war policy's range scan finds it.
     *
     * @return array{PlanetService, int} Target planet plus its owner's id.
     */
    private function createForeignTarget(PlayerService $bot): array
    {
        $home = $this->homePlanet($bot);
        $coords = $home->getPlanetCoordinates();

        $position = null;
        for ($candidate = 1; $candidate <= 15; $candidate++) {
            if ($candidate === $coords->position) {
                continue;
            }

            $occupied = Planet::where('galaxy', $coords->galaxy)
                ->where('system', $coords->system)
                ->where('planet', $candidate)
                ->exists();

            if (!$occupied) {
                $position = $candidate;
                break;
            }
        }

        $this->assertNotNull($position, 'No free position in the bot home system for a target planet.');

        $foreignUser = User::factory()->create(['time' => (string) Date::now()->timestamp]);
        UserTech::factory()->create(['user_id' => $foreignUser->id]);

        $planet = Planet::factory()->create([
            'user_id' => $foreignUser->id,
            'galaxy' => $coords->galaxy,
            'system' => $coords->system,
            'planet' => $position,
            'time_last_update' => (int) Date::now()->timestamp,
        ]);

        $target = resolve(PlanetServiceFactory::class)->makeForPlayer(
            resolve(PlayerServiceFactory::class)->make($foreignUser->id),
            $planet->id,
        );

        return [$target, $foreignUser->id];
    }

    /**
     * Pin both players to the same general score so the war policy's score
     * band accepts each other as targets.
     */
    private function setScore(int $userId, int $general, int|null $rank = null): void
    {
        $row = Highscore::where('player_id', $userId)->first();
        if ($row === null) {
            Highscore::forceCreate([
                'player_id' => $userId,
                'general' => $general,
                'general_rank' => $rank,
            ]);

            return;
        }

        $row->general = $general;
        if ($rank !== null) {
            $row->general_rank = $rank;
        }
        $row->save();
    }

    /**
     * Fake a fresh espionage report the bot owns: reports are owned through
     * the delivered message, exactly like the real spy mission creates them.
     * $ships/$defense model which intel tiers the probe actually revealed;
     * raid sims see these numbers (age-fuzzed), never the live planet.
     */
    private function createSpyIntel(PlayerService $spy, PlanetService $target, array $resources, array|null $ships = [], array|null $defense = []): void
    {
        $coords = $target->getPlanetCoordinates();
        $targetUserId = $target->getPlayer()?->getId();
        $this->assertNotNull($targetUserId);

        $report = EspionageReport::forceCreate([
            'planet_galaxy' => $coords->galaxy,
            'planet_system' => $coords->system,
            'planet_position' => $coords->position,
            'planet_type' => PlanetType::Planet->value,
            'planet_user_id' => $targetUserId,
            'resources' => $resources,
            'debris' => ['metal' => 0, 'crystal' => 0, 'deuterium' => 0],
            'buildings' => [],
            'research' => [],
            'ships' => $ships,
            'defense' => $defense,
            'player_info' => [],
        ]);

        Message::forceCreate([
            'user_id' => $spy->getId(),
            'key' => 'espionage_report',
            'espionage_report_id' => $report->id,
        ]);
    }

    /**
     * Force the raid probability roll so aggressive profiles always attempt
     * a raid on a visit (keeps the assertions deterministic).
     */
    private function forceRaidRoll(): void
    {
        config(['bots.war.raid_probability_scale' => 1.5]);
    }

    /**
     * Set a building level on a planet service directly.
     */
    private function setPlanetLevel(PlanetService $planet, string $machineName, int $level): void
    {
        $planet->setObjectLevel(ObjectService::getObjectByMachineName($machineName)->id, $level);
    }

    public function testSpiesNeighbouringForeignPlanet(): void
    {
        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);

        [$target] = $this->createForeignTarget($player);
        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore((int) $target->getPlayer()?->getId(), 50000);

        $home = $this->homePlanet($player);
        $home->addUnit('espionage_probe', 4);

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 6)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'Expected a probe mission on the neighbouring foreign planet.');
        $this->assertSame(2, $mission->espionage_probe);
    }

    public function testSkipsScoutWithoutProbeStock(): void
    {
        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);

        [$target] = $this->createForeignTarget($player);
        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore((int) $target->getPlayer()?->getId(), 50000);

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 6)->count(),
            'The brain must not dispatch spies without probes in stock.',
        );
    }

    /**
     * The probe build dice gate production below the stock target: the
     * espionage loop loses probes to counter-espionage, and an every-visit
     * refill turns the 1000-crystal probe into an economy-wide drain. With
     * the dice off the brain never queues a probe; with them on, an
     * eligible visit does. The dice themselves opt in per test (setUp pins
     * them to 0.0).
     */
    public function testProbeBuildDiceGateProbeProduction(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // The probe's own requirements (shipyard 3, combustion 3, espionage
        // 2) plus the stockpile: the visit's other orders pay for themselves
        // out of it, so the probe stays affordable on both visits.
        $this->setPlanetLevel($home, 'shipyard', 3);
        $player->setResearchLevel('combustion_drive', 3);
        $player->setResearchLevel('espionage_technology', 2);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        $probeId = ObjectService::getObjectByMachineName('espionage_probe')->id;
        $pendingProbes = fn (): int => (int) UnitQueue::where('planet_id', $home->getPlanetId())
            ->where('object_id', $probeId)
            ->where('processed', 0)
            ->sum('object_amount');

        // Dice off: the build gate is open (espionage 2, stock below target)
        // but no probe queues.
        config(['bots.war.spy.probe_build_chance' => 0.0]);
        $this->playOnce($bot);
        $this->assertSame(0, $pendingProbes(), 'The build dice must gate probe production.');

        // Clear the first visit's incidental orders (cargo bank, fleet mix,
        // defense): the unit queue shares the building queue's five-item cap
        // (UnitQueueTest), so those slots would compete with the probe and
        // starve it. This test isolates the dice gate; the cap paces orders
        // on its own.
        UnitQueue::where('planet_id', $home->getPlanetId())->where('processed', 0)->delete();

        // Dice on: the same eligible visit queues the probe.
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));
        config(['bots.war.spy.probe_build_chance' => 1.0]);
        $this->playOnce($bot);
        $this->assertSame(1, $pendingProbes(), 'An eligible visit that wins the build roll must queue the probe.');
    }

    /**
     * The probe hard cap (fork-original, best-effort) is the outer rail on
     * probe production: with the stock target raised past the cap and the
     * build dice on, a bot whose probe supply already reached the cap never
     * queues another probe, however eligible the visit. Scouting activity
     * is pinned off so no live neighbour can eat probes mid-test.
     */
    public function testProbeHardCapStopsProductionAtTheCap(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        $this->setPlanetLevel($home, 'shipyard', 3);
        $player->setResearchLevel('combustion_drive', 3);
        $player->setResearchLevel('espionage_technology', 2);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        // Open the build gate fully — stock target above the cap, dice on —
        // so only the hard cap can stop the queue.
        config([
            'bots.war.spy.activity.collector' => 0.0,
            'bots.war.spy.probe_stock_target' => 40,
            'bots.war.spy.probe_build_chance' => 1.0,
            'bots.war.spy.probe_hard_cap' => 25,
        ]);

        $home->addUnit('espionage_probe', 25);
        $this->playOnce($bot);

        $probeId = ObjectService::getObjectByMachineName('espionage_probe')->id;
        $pendingProbes = (int) UnitQueue::where('planet_id', $home->getPlanetId())
            ->where('object_id', $probeId)
            ->where('processed', 0)
            ->sum('object_amount');

        $this->assertSame(0, $pendingProbes, 'The hard cap must stop probe production once stock reaches the cap.');
    }

    /**
     * Pending shipyard orders count toward the probe hard cap: a visit may
     * fill the last headroom slot, but the next visit must not overshoot
     * the cap with an order for a probe that is still being built.
     */
    public function testProbeHardCapCountsPendingOrders(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        $this->setPlanetLevel($home, 'shipyard', 3);
        $player->setResearchLevel('combustion_drive', 3);
        $player->setResearchLevel('espionage_technology', 2);

        config([
            'bots.war.spy.activity.collector' => 0.0,
            'bots.war.spy.probe_stock_target' => 40,
            'bots.war.spy.probe_build_chance' => 1.0,
            'bots.war.spy.probe_hard_cap' => 25,
        ]);

        $probeId = ObjectService::getObjectByMachineName('espionage_probe')->id;
        $pendingProbes = fn (): int => (int) UnitQueue::where('planet_id', $home->getPlanetId())
            ->where('object_id', $probeId)
            ->where('processed', 0)
            ->sum('object_amount');

        // One slot of headroom under the cap (24 in stock, yard empty):
        // the visit fills it.
        $home->addUnit('espionage_probe', 24);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));
        $this->playOnce($bot);
        $this->assertSame(1, $pendingProbes(), 'The last headroom slot under the cap must queue a probe.');

        // The order is still pending: 24 in stock + 1 in the yard is the
        // cap, so the next visit must not overshoot.
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));
        $this->playOnce($bot);
        $this->assertSame(1, $pendingProbes(), 'Pending probe orders must count toward the hard cap.');
    }

    /**
     * Probes in flight on the bot's own missions count toward the hard cap:
     * with 23 in stock and 2 on an unprocessed spy mission the supply is at
     * the cap, so the visit must not queue another probe even though the
     * stock alone is below it.
     */
    public function testProbeHardCapCountsProbesInFlight(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        $this->setPlanetLevel($home, 'shipyard', 3);
        $player->setResearchLevel('combustion_drive', 3);
        $player->setResearchLevel('espionage_technology', 2);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        config([
            'bots.war.spy.activity.collector' => 0.0,
            'bots.war.spy.probe_stock_target' => 40,
            'bots.war.spy.probe_build_chance' => 1.0,
            'bots.war.spy.probe_hard_cap' => 25,
        ]);

        $home->addUnit('espionage_probe', 23);
        $inFlight = new FleetMission();
        $inFlight->user_id = $bot->user_id;
        $inFlight->planet_id_from = $home->getPlanetId();
        $inFlight->mission_type = 6;
        $inFlight->espionage_probe = 2;
        $inFlight->time_departure = (int) Date::now()->subMinutes(5)->timestamp;
        $inFlight->time_arrival = (int) Date::now()->addHours(2)->timestamp;
        $inFlight->save();

        $this->playOnce($bot);

        $probeId = ObjectService::getObjectByMachineName('espionage_probe')->id;
        $pendingProbes = (int) UnitQueue::where('planet_id', $home->getPlanetId())
            ->where('object_id', $probeId)
            ->where('processed', 0)
            ->sum('object_amount');

        $this->assertSame(0, $pendingProbes, 'Probes in flight must count toward the hard cap.');
    }

    public function testRaidsRichTargetWithFreshIntel(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'Expected an attack on the rich, un defended, scouted target.');
        $this->assertGreaterThan(0, $mission->light_fighter);
    }

    /**
     * Fleet sizing: the fraction ladder is tried smallest first, so an
     * undefended loot target must draw only the smallest strike fraction —
     * never the bulk of the navy.
     */
    public function testRaidLaunchesSmallestSufficientFleet(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $stock = $home->getShipUnits()->getAmountByMachineName('light_fighter');
        $smallest = (float) config('bots.war.attack.fleet_fractions.0');

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'Expected an attack on the rich, un defended, scouted target.');
        $this->assertSame(
            (int) floor($stock * $smallest),
            (int) $mission->light_fighter,
            'An undefended target must draw only the smallest strike fraction, not the whole navy.',
        );
    }

    /**
     * A fraction below the minimum strike fleet size is not worth sending at
     * all; the ladder steps up to the next fraction instead.
     */
    public function testRaidStepsUpWhenSmallestFractionIsTooSmallForAStrike(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 40);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'Expected an attack with the 40% fraction fleet.');

        // 40 light fighters: the 20% fraction (8) sits below the 10-unit
        // strike minimum, so the 40% fraction (16) must be the one leaving.
        $this->assertSame(16, (int) $mission->light_fighter);
    }

    /**
     * The undefendable (soft target) marking is decided by the biggest
     * fraction losing: targets the navy cannot beat must not eat attack
     * missions — a banked missile volley is the answer instead.
     */
    public function testUndefendableTargetDrawsMissilesNotTheAttackFleet(): void
    {
        $this->forceRaidRoll();
        config()->set('bots.war.missiles.probability', 1.0);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));
        $target->addUnit('light_fighter', 2000);

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        // The 2000 fighters were revealed by the report — the raid sim now
        // fights the intel, so the soft target has to be soft in the report.
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ], ['light_fighter' => 2000]);

        $home = $this->homePlanet($player);
        $this->setPlanetLevel($home, 'missile_silo', 4);

        $player->setResearchLevel('impulse_drive', 5);
        $home->addUnit('light_fighter', 200);
        $home->addUnit('interplanetary_missile', 10);
        $home->addResources(new Resources(0, 0, 5000000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 1)->count(),
            'The navy must not be thrown away against unbeatable force.',
        );

        $volley = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 10)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($volley, 'A soft target that beats the biggest fraction must draw a missile volley.');
        $this->assertGreaterThanOrEqual((int) config('bots.war.missiles.volley_min', 4), (int) $volley->interplanetary_missile);
    }

    public function testRaidCooldownSkipsRecentlyAttackedTarget(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);

        // An attack we launched two hours ago that came home intact: the
        // avoid list does not apply, so only the cooldown may block a re-raid.
        $homeCoords = $home->getPlanetCoordinates();
        $targetCoords = $target->getPlanetCoordinates();
        $now = (int) Date::now()->timestamp;

        $attack = FleetMission::forceCreate([
            'user_id' => $bot->user_id,
            'mission_type' => 1,
            'planet_id_from' => $home->getPlanetId(),
            'galaxy_from' => $homeCoords->galaxy,
            'system_from' => $homeCoords->system,
            'position_from' => $homeCoords->position,
            'planet_id_to' => $target->getPlanetId(),
            'galaxy_to' => $targetCoords->galaxy,
            'system_to' => $targetCoords->system,
            'position_to' => $targetCoords->position,
            'time_departure' => $now - 7200,
            'time_arrival' => $now - 3600,
            'processed' => 1,
            'canceled' => 0,
            'light_fighter' => 100,
        ]);

        FleetMission::forceCreate([
            'user_id' => $bot->user_id,
            'mission_type' => 1,
            'parent_id' => $attack->id,
            'planet_id_from' => $target->getPlanetId(),
            'galaxy_from' => $targetCoords->galaxy,
            'system_from' => $targetCoords->system,
            'position_from' => $targetCoords->position,
            'planet_id_to' => $home->getPlanetId(),
            'galaxy_to' => $homeCoords->galaxy,
            'system_to' => $homeCoords->system,
            'position_to' => $homeCoords->position,
            'time_departure' => $now - 3600,
            'time_arrival' => $now + 3600,
            'processed' => 0,
            'canceled' => 0,
            'light_fighter' => 100,
        ]);

        $this->playOnce($bot);

        $this->assertSame(
            1,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 1)
                ->where('galaxy_to', $targetCoords->galaxy)
                ->where('system_to', $targetCoords->system)
                ->where('position_to', $targetCoords->position)
                ->count(),
            'Only the pre-existing attack may exist; the cooldown blocks a repeat raid.',
        );
    }

    public function testProtectsTopRankedHuman(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        // Same score band so the only thing that can stop the raid is rank
        // protection, and a juicy report so the target looks worth raiding.
        $this->setScore((int) $bot->user_id, 500000);
        $this->setScore($targetUserId, 500000, 3);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addUnit('espionage_probe', 4);

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->whereIn('mission_type', [1, 6])
                ->count(),
            'Humans inside the leaderboard top ranks must never be scouted or raided.',
        );
    }

    public function testCollectorNeverRaids(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 1)->count(),
            'Low-aggression profiles pass below the attack gate and must not raid.',
        );
    }

    /**
     * The salvage-first gate (bots.war.salvage_first): a general without
     * recyclers resting in its harbors scouts but does not raid — not even
     * the missile volley that follows a raid its own sim says it cannot
     * win. Every kill would become a debris field nobody harvests until
     * the standing salvage corps builds the first hull.
     */
    public function testGeneralWithoutRecyclersHoldsRaids(): void
    {
        config([
            'bots.war.salvage_first.enabled' => true,
            'bots.war.missiles.probability' => 1.0,
        ]);
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));
        $target->addUnit('light_fighter', 2000);

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        // The 2000 fighters were revealed by the report — un gated, the sim
        // would fold and the missile volley would fly instead.
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ], ['light_fighter' => 2000]);

        $home = $this->homePlanet($player);
        $this->setPlanetLevel($home, 'missile_silo', 4);
        $player->setResearchLevel('impulse_drive', 5);
        $home->addUnit('light_fighter', 200);
        $home->addUnit('interplanetary_missile', 10);
        $home->addResources(new Resources(0, 0, 5000000, 0));

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->whereIn('mission_type', [1, 10])->count(),
            'A general without recyclers must hold raids and their missile follow-up under the salvage-first gate.',
        );
    }

    /**
     * The gate lifts the moment a recycler rests in the harbor: the raid
     * launches and the recycler rides along as the debris escort, so the
     * battlefield the fight makes is looted the hour it ends.
     */
    public function testGeneralWithARestlingRecyclerRaids(): void
    {
        config(['bots.war.salvage_first.enabled' => true]);
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addUnit('recycler', 1);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'The salvage-first gate must lift once a recycler rests in the harbor.');
        $this->assertGreaterThanOrEqual(
            1,
            (int) $mission->recycler,
            'The resting recycler must ride the raid as the debris escort.',
        );
    }

    /**
     * The gate is profile-scoped: a general bot absent from the configured
     * profile list raids without recyclers, exactly as before.
     */
    public function testSalvageFirstGateLeavesUnlistedProfilesAlone(): void
    {
        config([
            'bots.war.salvage_first.enabled' => true,
            'bots.war.salvage_first.profiles' => ['discoverer'],
        ]);
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'Profiles outside the salvage-first list must raid un gated.');
    }

    public function testSavesFleetFromOverwhelmingIncomingAttack(): void
    {
        config([
            'bots.war.raid_probability_scale' => 0.0,
            'bots.war.save_fleet.attempt_chance' => 1.0,
        ]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('astrophysics', 1);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 20);
        $home->addResources(new Resources(0, 0, 50000, 0));

        // Bots spawn with a second planet, which the policy would evacuate
        // to by transport. Remove it so this exercises the deep space
        // expedition fallback for single-planet bots.
        Planet::where('user_id', $bot->user_id)
            ->where('id', '!=', $home->getPlanetId())
            ->delete();

        $attackerUser = User::factory()->create();
        UserTech::factory()->create(['user_id' => $attackerUser->id]);

        $coords = $home->getPlanetCoordinates();
        $now = (int) Date::now()->timestamp;
        FleetMission::forceCreate([
            'user_id' => $attackerUser->id,
            'mission_type' => 1,
            'planet_id_to' => $home->getPlanetId(),
            'galaxy_to' => $coords->galaxy,
            'system_to' => $coords->system,
            'position_to' => $coords->position,
            'time_departure' => $now,
            'time_arrival' => $now + 7200,
            'processed' => 0,
            'canceled' => 0,
            'light_fighter' => 150,
        ]);

        $this->playOnce($bot);

        // Single-planet bot: the evacuation target is a deep space
        // expedition (position 16) rather than another own planet.
        $save = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 15)
            ->where('position_to', 16)
            ->first();

        $this->assertNotNull($save, 'Outnumbered fleet should flee to deep space.');
        $this->assertGreaterThanOrEqual(5, $save->light_fighter);
    }

    public function testSavesFleetFromIncomingAcsAttack(): void
    {
        config([
            'bots.war.raid_probability_scale' => 0.0,
            'bots.war.save_fleet.attempt_chance' => 1.0,
        ]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('astrophysics', 1);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 20);
        $home->addResources(new Resources(0, 0, 50000, 0));

        // Single-planet scenario again: the ACS fleet must read as a threat
        // exactly like a plain attack, so the fleet flees to deep space.
        Planet::where('user_id', $bot->user_id)
            ->where('id', '!=', $home->getPlanetId())
            ->delete();

        $attackerUser = User::factory()->create();
        UserTech::factory()->create(['user_id' => $attackerUser->id]);

        $coords = $home->getPlanetCoordinates();
        $now = (int) Date::now()->timestamp;
        FleetMission::forceCreate([
            'user_id' => $attackerUser->id,
            'mission_type' => 2,
            'planet_id_to' => $home->getPlanetId(),
            'galaxy_to' => $coords->galaxy,
            'system_to' => $coords->system,
            'position_to' => $coords->position,
            'time_departure' => $now,
            'time_arrival' => $now + 7200,
            'processed' => 0,
            'canceled' => 0,
            'light_fighter' => 150,
        ]);

        $this->playOnce($bot);

        $save = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 15)
            ->where('position_to', 16)
            ->first();

        $this->assertNotNull($save, 'ACS attack inbound should trigger the fleet save too.');
        $this->assertGreaterThanOrEqual(5, $save->light_fighter);
    }

    public function testFleetSaveHavenSkipsAcsTargetedPlanet(): void
    {
        config([
            'bots.war.raid_probability_scale' => 0.0,
            'bots.war.save_fleet.attempt_chance' => 1.0,
        ]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('astrophysics', 1);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 20);
        $home->addResources(new Resources(0, 0, 50000, 0));

        // The second colony is the only transport haven — but an ACS fleet
        // is inbound on it, so it must not be used as the shelter.
        $colony = $this->secondPlanet($player);
        $colony->addUnit('light_fighter', 10);
        $colony->addResources(new Resources(0, 0, 50000, 0));

        $attackerUser = User::factory()->create();
        UserTech::factory()->create(['user_id' => $attackerUser->id]);

        $now = (int) Date::now()->timestamp;

        // Plain attack on the home world (triggers the save) and an ACS
        // attack on the colony (contaminates the haven).
        $homeCoords = $home->getPlanetCoordinates();
        FleetMission::forceCreate([
            'user_id' => $attackerUser->id,
            'mission_type' => 1,
            'planet_id_to' => $home->getPlanetId(),
            'galaxy_to' => $homeCoords->galaxy,
            'system_to' => $homeCoords->system,
            'position_to' => $homeCoords->position,
            'time_departure' => $now,
            'time_arrival' => $now + 7200,
            'processed' => 0,
            'canceled' => 0,
            'light_fighter' => 150,
        ]);

        $colonyCoords = $colony->getPlanetCoordinates();
        FleetMission::forceCreate([
            'user_id' => $attackerUser->id,
            'mission_type' => 2,
            'planet_id_to' => $colony->getPlanetId(),
            'galaxy_to' => $colonyCoords->galaxy,
            'system_to' => $colonyCoords->system,
            'position_to' => $colonyCoords->position,
            'time_departure' => $now,
            'time_arrival' => $now + 7500,
            'processed' => 0,
            'canceled' => 0,
            'light_fighter' => 150,
        ]);

        $this->playOnce($bot);

        // Whatever fled, it must not have transported onto the ACS-targeted
        // colony; with both planets endangered the only shelter is deep space.
        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 3)
                ->where('galaxy_to', $colonyCoords->galaxy)
                ->where('system_to', $colonyCoords->system)
                ->where('position_to', $colonyCoords->position)
                ->count(),
            'An ACS-targeted planet must never serve as the fleet-save haven.',
        );

        $this->assertGreaterThan(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 15)
                ->where('position_to', 16)
                ->count(),
            'With every planet endangered the save should go to deep space.',
        );
    }

    public function testFleetSaveOnlyAttemptedOnTheRoll(): void
    {
        config([
            'bots.war.raid_probability_scale' => 0.0,
            'bots.war.save_fleet.attempt_chance' => 0.0,
        ]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('astrophysics', 1);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 20);
        $home->addResources(new Resources(0, 0, 50000, 0));

        $attackerUser = User::factory()->create();
        UserTech::factory()->create(['user_id' => $attackerUser->id]);

        $coords = $home->getPlanetCoordinates();
        $now = (int) Date::now()->timestamp;
        FleetMission::forceCreate([
            'user_id' => $attackerUser->id,
            'mission_type' => 1,
            'planet_id_to' => $home->getPlanetId(),
            'galaxy_to' => $coords->galaxy,
            'system_to' => $coords->system,
            'position_to' => $coords->position,
            'time_departure' => $now,
            'time_arrival' => $now + 7200,
            'processed' => 0,
            'canceled' => 0,
            'light_fighter' => 150,
        ]);

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->whereIn('mission_type', [3, 15])
                ->count(),
            'A failed attempt roll must leave the fleet sitting in the harbor.',
        );
    }

    /**
     * Raid sims are intel-bound: a base bristling with live defenses whose
     * fresh report shows an open door still gets raided — the bot has no
     * way to know what the database knows.
     */
    public function testRaidBlindsidedByDefensesItNeverSpied(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));
        $target->addUnit('light_fighter', 2000);

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'The sim fights the report — the raid walks into the unreported wall.');
    }

    /**
     * The mirror image: a live softie whose report shows a wall of fighters
     * must NOT be attacked — the sim never peeks at the empty real base.
     */
    public function testRaidStandsDownAgainstADeadlyReport(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ], ['light_fighter' => 3000]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 1)
                ->where('galaxy_to', $coords->galaxy)
                ->where('system_to', $coords->system)
                ->where('position_to', $coords->position)
                ->count(),
            'A wall in the report must scare the sim even when the real base is empty.',
        );
    }

    /**
     * Overconfidence dice: with the gamble forced, the bot attacks even a
     * report it just lost every simulation against.
     */
    public function testOverconfidentGambleAttacksDespiteLosingSims(): void
    {
        $this->forceRaidRoll();
        config(['bots.war.attack.gamble_chance' => 1.0]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ], ['light_fighter' => 3000]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'The forced gamble must throw the fleet anyway.');
    }

    /**
     * A report that never reached the ships/defense tier falls back to the
     * score-eyeballed guess — the raid proceeds instead of stalling.
     */
    public function testRaidEyeballsTargetWithoutDefenseIntel(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ], null, null);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'No defense tier means the eyeball guess, not a stalled decision.');
    }

    public function testSpyVisitCanBeForgotten(): void
    {
        config(['bots.war.spy.forget_chance' => 1.0]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);

        [$target] = $this->createForeignTarget($player);
        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore((int) $target->getPlayer()?->getId(), 50000);

        $home = $this->homePlanet($player);
        $home->addUnit('espionage_probe', 4);

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 6)->count(),
            'A forced forget roll must skip the scouting visit entirely.',
        );
    }

    public function testSpyActivityDiceGatesScoutingVisits(): void
    {
        // The per-profile activity dice sit between the forget dice and the
        // target scan: a zero-activity profile skips every visit, a full
        // one scouts every visit it does not forget.
        $turtles = $this->createBot('general');
        $hunters = $this->createBot('general');

        foreach ([[$turtles, 0.0], [$hunters, 1.0]] as [$bot, $activity]) {
            config(['bots.war.spy.activity' => ['general' => $activity]]);

            $player = $this->reloadPlayer($bot);
            $player->setResearchLevel('espionage_technology', 3);

            [$target] = $this->createForeignTarget($player);
            $this->setScore((int) $bot->user_id, 50000);
            $this->setScore((int) $target->getPlayer()?->getId(), 50000);

            $home = $this->homePlanet($player);
            $home->addUnit('espionage_probe', 4);

            $this->playOnce($bot);
        }

        $this->assertSame(
            0,
            FleetMission::where('user_id', $turtles->user_id)->where('mission_type', 6)->count(),
            'A zero-activity profile must skip the scouting visit entirely.',
        );
        $this->assertSame(
            1,
            FleetMission::where('user_id', $hunters->user_id)->where('mission_type', 6)->count(),
            'A full-activity profile must scout every visit.',
        );
    }

    public function testProbePayloadIsCappedByActualStock(): void
    {
        config(['bots.war.spy.probe_choices' => [3 => 100]]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);

        [$target] = $this->createForeignTarget($player);
        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore((int) $target->getPlayer()?->getId(), 50000);

        $home = $this->homePlanet($player);
        $home->addUnit('espionage_probe', 2);

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 6)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission);
        $this->assertSame(2, (int) $mission->espionage_probe, 'Wanted 3 probes, ships the 2 in the hangar.');
    }

    public function testSpyPreferRicherNeighbour(): void
    {
        config(['bots.war.spy.scan_score_bias' => true]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);
        $this->setScore((int) $bot->user_id, 50000);

        [$poor] = $this->createForeignTarget($player);
        $this->setScore((int) $poor->getPlayer()?->getId(), 20000, 50);

        [$rich] = $this->createForeignTarget($player);
        $this->setScore((int) $rich->getPlayer()?->getId(), 100000, 40);

        $home = $this->homePlanet($player);
        $home->addUnit('espionage_probe', 4);

        $this->playOnce($bot);

        $richCoords = $rich->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 6)
            ->where('galaxy_to', $richCoords->galaxy)
            ->where('system_to', $richCoords->system)
            ->where('position_to', $richCoords->position)
            ->first();

        $this->assertNotNull($mission, 'The scan queue must eye the rich neighbour first.');
    }

    /**
     * Create a foreign player whose planet sits `systemOffset` systems
     * beyond the bot's furthest same-galaxy colony — outside the normal
     * scan ring but (at default hunt settings) inside the far-hunt ring.
     *
     * @return array{PlanetService, int} Target planet plus its owner's id.
     */
    private function createForeignTargetFar(PlayerService $bot, int $systemOffset): array
    {
        $home = $this->homePlanet($bot);
        $coords = $home->getPlanetCoordinates();

        $system = $coords->system;
        foreach ($bot->planets->allPlanets() as $planet) {
            $planetCoords = $planet->getPlanetCoordinates();
            if ($planetCoords->galaxy === $coords->galaxy) {
                $system = max($system, $planetCoords->system);
            }
        }
        $system += $systemOffset;

        $position = null;
        for ($candidate = 1; $candidate <= 15; $candidate++) {
            $occupied = Planet::where('galaxy', $coords->galaxy)
                ->where('system', $system)
                ->where('planet', $candidate)
                ->exists();

            if (!$occupied) {
                $position = $candidate;
                break;
            }
        }

        $this->assertNotNull($position, "No free position in system {$system} for a far target planet.");

        $foreignUser = User::factory()->create(['time' => (string) Date::now()->timestamp]);
        UserTech::factory()->create(['user_id' => $foreignUser->id]);

        $planet = Planet::factory()->create([
            'user_id' => $foreignUser->id,
            'galaxy' => $coords->galaxy,
            'system' => $system,
            'planet' => $position,
            'time_last_update' => (int) Date::now()->timestamp,
        ]);

        $target = resolve(PlanetServiceFactory::class)->makeForPlayer(
            resolve(PlayerServiceFactory::class)->make($foreignUser->id),
            $planet->id,
        );

        return [$target, $foreignUser->id];
    }

    public function testHunterScoutsWeakTargetBeyondTheScanRing(): void
    {
        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);
        $this->setScore((int) $bot->user_id, 50000);

        // Weak enough that even the score band's floor would reject it —
        // the hunt ring waives that floor: small fish are the whole point.
        [$target, $targetUserId] = $this->createForeignTargetFar($player, 10);
        $this->setScore($targetUserId, 5000);

        $home = $this->homePlanet($player);
        $home->addUnit('espionage_probe', 2);

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 6)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'A general must chase weak prey beyond the normal scan ring.');
    }

    public function testHunterIgnoresStrongTargetBeyondTheScanRing(): void
    {
        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);
        $this->setScore((int) $bot->user_id, 50000);

        // Inside the normal score band, but above the hunt ceiling — the
        // far ring only admits prey we can clearly outclass.
        [$target, $targetUserId] = $this->createForeignTargetFar($player, 10);
        $this->setScore($targetUserId, 40000);

        $home = $this->homePlanet($player);
        $home->addUnit('espionage_probe', 2);

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 6)->count(),
            'Far targets we cannot outclass must stay unscouted.',
        );
    }

    public function testMildProfileNeverHuntsBeyondTheScanRing(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);
        $this->setScore((int) $bot->user_id, 50000);

        [$target] = $this->createForeignTargetFar($player, 10);
        $this->setScore((int) $target->getPlayer()?->getId(), 5000);

        $home = $this->homePlanet($player);
        $home->addUnit('espionage_probe', 2);

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 6)
                ->where('galaxy_to', $coords->galaxy)
                ->where('system_to', $coords->system)
                ->where('position_to', $coords->position)
                ->count(),
            'Only aggressive personalities get the far-hunt ring.',
        );
    }

    public function testRaidEscortsARecyclerForTheDebris(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addUnit('recycler', 3);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'Expected the standard rich-target raid to launch.');
        $this->assertSame(1, (int) $mission->recycler, 'The strike group escorts one recycler by default.');
    }

    public function testRecyclerEscortIsCappedByStock(): void
    {
        config(['bots.war.attack.recycler_escort_max' => 3]);
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addUnit('recycler', 2);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'Expected the standard rich-target raid to launch.');
        $this->assertSame(2, (int) $mission->recycler, 'The launch planet only had two recyclers.');
    }

    /**
     * Make an account look logged-out past the farm doctrine's 7-day
     * inactivity signal (the same last-login column the galaxy grid shows).
     */
    private function makeInactive(int $userId): void
    {
        User::where('id', $userId)->update(['time' => (string) Date::now()->subDays(8)->timestamp]);
    }

    public function testFarmsInactiveTargetBelowTheScoreBand(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        // Below the score band's floor AND under the peacetime loot floor —
        // only the farm waivers put this target in play at all.
        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(8000, 0, 0, 0));
        $this->makeInactive($targetUserId);

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 5000);
        $this->createSpyIntel($player, $target, [
            'metal' => 8000,
            'crystal' => 0,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'AFK accounts are farm prey regardless of score band.');
    }

    public function testActiveTargetBelowTheScoreBandStaysUntouched(): void
    {
        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(8000, 0, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 5000);

        $home = $this->homePlanet($player);
        $home->addUnit('espionage_probe', 2);
        $home->addUnit('light_fighter', 200);

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->whereIn('mission_type', [1, 6])
                ->where('galaxy_to', $coords->galaxy)
                ->where('system_to', $coords->system)
                ->where('position_to', $coords->position)
                ->count(),
            'Active accounts below the score band must not even be scouted.',
        );
    }

    public function testMildProfileFarmsInactiveTarget(): void
    {
        config(['bots.war.farm.raid_chance' => 1.0]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));
        $this->makeInactive($targetUserId);

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'Even mild profiles take a swipe at AFK accounts.');
    }

    /**
     * A confirmed empty AFK farm gets the transport bank, not the war
     * fleet: the bot fields zero military ships, so the raid can only
     * happen if the cargo rides the attack mission alone (fork-original
     * cargo raid).
     */
    public function testCargoRaidFarmsConfirmedEmptyAfkFarmWithoutWarFleet(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));
        $this->makeInactive($targetUserId);

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 5000);
        // Deep report: ships AND defenses both seen, both empty.
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        // Cargo only — the bot fields no military ship at all, and the
        // large-cargo bank sits exactly at its standing target so no
        // logistics or bank rebuild can steal the transports.
        $home = $this->homePlanet($player);
        $home->addUnit('large_cargo', 5);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'A confirmed empty AFK farm must be worth a cargo raid.');
        $this->assertGreaterThan(0, (int) $mission->large_cargo, 'The cargo bank must ride the loot run.');
        $this->assertSame(
            0,
            (int) $mission->light_fighter + (int) $mission->heavy_fighter + (int) $mission->cruiser,
            'The war fleet must stay home for an empty base.',
        );
    }

    /**
     * The cargo raid needs a confirmed empty base: a reported gun battery
     * means the transports would fly into a fight — no cargo raid, and
     * this bot fields no war fleet to fall back on, so nothing launches.
     */
    public function testCargoRaidSkipsFarmWithReportedDefenses(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));
        $this->makeInactive($targetUserId);

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 5000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ], [], ['rocket_launcher' => 2000]);

        $home = $this->homePlanet($player);
        $home->addUnit('large_cargo', 5);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 1)
                ->where('galaxy_to', $coords->galaxy)
                ->where('system_to', $coords->system)
                ->where('position_to', $coords->position)
                ->count(),
            'Transports must not fly into a reported battery.',
        );
    }

    /**
     * Shallow intel never qualifies for a cargo raid: a one-probe report
     * shows resources only — ships and defenses stay null, not zero — so
     * the bot cannot know the base is empty and the transports stay home.
     */
    public function testCargoRaidNeedsDeepIntel(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));
        $this->makeInactive($targetUserId);

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 5000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ], null, []);

        $home = $this->homePlanet($player);
        $home->addUnit('large_cargo', 5);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 1)
                ->where('galaxy_to', $coords->galaxy)
                ->where('system_to', $coords->system)
                ->where('position_to', $coords->position)
                ->count(),
            'Shallow intel must not send transports blind.',
        );
    }

    public function testDefendedFarmTargetDrawsMissileSoftening(): void
    {
        $this->forceRaidRoll();
        config()->set('bots.war.missiles.probability', 1.0);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        // Loot under the peacetime floor but above the farm floor, behind
        // a reported gun battery the strike fractions cannot crack: the
        // farm doctrine answers with missiles, not with the navy.
        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(5000, 0, 0, 0));
        $this->makeInactive($targetUserId);

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 5000,
            'crystal' => 0,
            'deuterium' => 0,
        ], [], ['light_laser' => 2000]);

        $home = $this->homePlanet($player);
        $this->setPlanetLevel($home, 'missile_silo', 4);
        $player->setResearchLevel('impulse_drive', 5);
        $home->addUnit('light_fighter', 200);
        $home->addUnit('interplanetary_missile', 10);
        $home->addResources(new Resources(0, 0, 5000000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 1)->count(),
            'The navy must not be thrown against the reported battery.',
        );

        $volley = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 10)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($volley, 'A defended AFK target must draw missile softening.');
    }

    public function testSpiesUpwardOnWealthierNeighbour(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);
        $this->setScore((int) $bot->user_id, 10000);

        // 15x our score: far beyond the raid score band's ceiling, inside
        // the upward-scouting interest cap — the rich neighbour gets a
        // probe visit anyway; the battle sim decides what comes of it.
        // Rank 42 pins the target outside the top-10 human protection
        // pool: the factory observer's auto-rank follows shared-table
        // state, which differs between sequential and parallel runs.
        [$target, $targetUserId] = $this->createForeignTarget($player);
        $this->setScore($targetUserId, 150000, 42);

        $home = $this->homePlanet($player);
        $home->addUnit('espionage_probe', 2);

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 6)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'Richer neighbours must be scouted even beyond the score band.');
    }

    public function testUpwardTargetBeyondTheInterestCapStaysUnscouted(): void
    {
        config(['bots.war.upward.max_score_multiple' => 10]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $player->setResearchLevel('espionage_technology', 3);
        $this->setScore((int) $bot->user_id, 10000);

        // 15x own score, cap at 10x: beyond the cap even scouting is
        // daydreaming. Rank 42 keeps the target out of the top-10
        // protection pool so it is skipped for the cap, not protection.
        [$target, $targetUserId] = $this->createForeignTarget($player);
        $this->setScore($targetUserId, 150000, 42);

        $home = $this->homePlanet($player);
        $home->addUnit('espionage_probe', 2);

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->whereIn('mission_type', [1, 6])
                ->where('galaxy_to', $coords->galaxy)
                ->where('system_to', $coords->system)
                ->where('position_to', $coords->position)
                ->count(),
            'Targets beyond the upward interest cap must stay unscouted.',
        );
    }

    public function testBreakthroughRaidOnWealthierTarget(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        // Rich target 15x our score; the fresh report shows the guns are
        // paper — the sim says breakable, so the wall goes up and the
        // loot pig gets visited.
        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(800000, 400000, 0, 0));

        $this->setScore((int) $bot->user_id, 10000);
        $this->setScore($targetUserId, 150000, 42);
        $this->createSpyIntel($player, $target, [
            'metal' => 800000,
            'crystal' => 400000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'A breakable rich target beyond the score band must be raided.');
    }

    public function testAttackFleetsNeverCarrySpyProbes(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        // A fat probe pen in the harbor: spy drones fly espionage
        // missions only — attack waves stay combat ships plus the loot
        // escorts (cargo/recycler), never scouts of any kind.
        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addUnit('espionage_probe', 6);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $missions = FleetMission::where('user_id', $bot->user_id)
            ->whereIn('mission_type', [1, 2])
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->get();

        $this->assertGreaterThan(0, $missions->count(), 'Expected the rich-target raid to launch.');

        foreach ($missions as $mission) {
            $this->assertSame(0, (int) $mission->espionage_probe, 'Spy drones must never join an attack fleet.');
        }
    }
}
