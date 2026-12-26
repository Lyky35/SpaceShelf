<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use OGame\Bots\Brain\BotBrain;
use OGame\Bots\Brain\SnapshotBuilder;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\BattleReport;
use OGame\Models\Bot;
use OGame\Models\DebrisField;
use OGame\Models\Enums\PlanetType;
use OGame\Models\EspionageReport;
use OGame\Models\FleetMission;
use OGame\Models\Message;
use OGame\Models\Planet;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Models\UnitQueue;
use OGame\Models\User;
use OGame\Models\UserTech;
use OGame\Services\DebrisFieldService;
use OGame\Services\ObjectService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use Tests\IsolatedAccountTestCase;

/**
 * Recycler policy (the A-F revisit): battlefield salvage runs to coordinates
 * the bot's own reports remember, a peacetime standing corps, moon harbors,
 * own-yard-first and richest-field-first ordering, recyclers under fleet
 * save, and the human mistake dice. Baseline dice are pinned off in setUp;
 * each dice-specific test opts its die back in.
 */
class BotRecyclerPolicyTest extends IsolatedAccountTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bots.recycle.forget_chance' => 0.0,
            'bots.recycle.value_fuzz' => 0.0,
            'bots.recycle.corps_target' => 0,
            'bots.recycle.peek_chance' => 0.0,
            'bots.war.raid_probability_scale' => 0.0,
        ]);
    }

    private function createBot(string $profile): Bot
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => $profile]));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        $personality = $bot->personality;
        $personality['habits'] = [];
        $bot->personality = $personality;
        $bot->save();

        return $bot;
    }

    private function reloadPlayer(Bot $bot): PlayerService
    {
        return resolve(PlayerServiceFactory::class)->make($bot->user_id, true);
    }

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

    private function homePlanet(PlayerService $player): PlanetService
    {
        $home = $player->planets->first();
        $this->assertNotNull($home);

        return $home;
    }

    /**
     * Positions this test already handed out. Debris does not occupy a
     * planet row, so the planet check alone would hand the same spot to
     * consecutive callers.
     *
     * @var array<int, bool>
     */
    private array $handedOutPositions = [];

    /**
     * A free planet position in the bot's home system.
     */
    private function freeCoordinate(PlayerService $player): Coordinate
    {
        $home = $this->homePlanet($player)->getPlanetCoordinates();

        for ($position = 1; $position <= 15; $position++) {
            if ($position === $home->position || ($this->handedOutPositions[$position] ?? false)) {
                continue;
            }

            if (
                Planet::where('galaxy', $home->galaxy)
                    ->where('system', $home->system)
                    ->where('planet', $position)
                    ->exists()
            ) {
                continue;
            }

            $this->handedOutPositions[$position] = true;

            return new Coordinate($home->galaxy, $home->system, $position);
        }

        $this->fail('No free position in the bot home system.');
    }

    private function createDebrisField(PlayerService $player, Coordinate $coordinate, Resources $resources): void
    {
        $field = resolve(DebrisFieldService::class, ['playerService' => $player]);
        $field->loadOrCreateForCoordinates($coordinate);
        $field->appendResources($resources);
        $field->save();
    }

    /**
     * Fake a battle report the bot owns (delivered message = ownership,
     * exactly like the attack mission creates it). The report remembers the
     * debris field the battle just made at these coordinates.
     */
    private function createBattleReport(Bot $bot, Coordinate $coordinate, array $debris, int $ageHours = 0): void
    {
        $report = BattleReport::forceCreate([
            'planet_galaxy' => $coordinate->galaxy,
            'planet_system' => $coordinate->system,
            'planet_position' => $coordinate->position,
            'planet_type' => PlanetType::Planet->value,
            'debris' => $debris,
            'created_at' => Date::now()->subHours($ageHours),
        ]);

        Message::forceCreate([
            'user_id' => (int) $bot->user_id,
            'key' => 'battle_report',
            'battle_report_id' => $report->id,
        ]);
    }

    /**
     * Fake a foreign planet plus a spy report of ours that saw its debris
     * field — the second salvage intel source.
     */
    private function createSpiedForeignTarget(PlayerService $bot): Planet
    {
        $coordinate = $this->freeCoordinate($bot);

        $foreignUser = User::factory()->create();
        UserTech::factory()->create(['user_id' => $foreignUser->id]);

        $planet = Planet::factory()->create([
            'user_id' => $foreignUser->id,
            'galaxy' => $coordinate->galaxy,
            'system' => $coordinate->system,
            'planet' => $coordinate->position,
            'time_last_update' => (int) Date::now()->timestamp,
        ]);

        $report = EspionageReport::forceCreate([
            'planet_galaxy' => $coordinate->galaxy,
            'planet_system' => $coordinate->system,
            'planet_position' => $coordinate->position,
            'planet_type' => PlanetType::Planet->value,
            'planet_user_id' => $foreignUser->id,
            'resources' => ['metal' => 0, 'crystal' => 0, 'deuterium' => 0],
            'debris' => ['metal' => 30000, 'crystal' => 15000, 'deuterium' => 0],
            'buildings' => [],
            'research' => [],
            'ships' => [],
            'defense' => [],
            'player_info' => [],
        ]);

        Message::forceCreate([
            'user_id' => $bot->getId(),
            'key' => 'espionage_report',
            'espionage_report_id' => $report->id,
        ]);

        return $planet;
    }

    /**
     * Plant an incoming foreign attack fleet at the bot's home coordinates.
     */
    private function createIncomingThreat(PlanetService $home, int $fighters): void
    {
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
            'light_fighter' => $fighters,
        ]);
    }

    public function testSalvagesDebrisFromOwnBattleReport(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 2);
        $home->addResources(new Resources(0, 0, 60000, 0));

        $coords = $this->freeCoordinate($player);
        $this->createDebrisField($player, $coords, new Resources(40000, 20000, 0, 0));
        $this->createBattleReport($bot, $coords, ['metal' => 40000, 'crystal' => 20000, 'deuterium' => 0]);

        $this->playOnce($bot);

        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 8)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->where('type_to', PlanetType::DebrisField->value)
            ->first();

        $this->assertNotNull($mission, 'The bot should mow the wreck its own report describes.');
    }

    public function testSalvageNeverPeeksAtUnreportedFields(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 2);
        $home->addResources(new Resources(0, 0, 60000, 0));

        // Field exists, but no battle or spy report mentions it: a bot that
        // queried the debris table would know; this one must not.
        $coords = $this->freeCoordinate($player);
        $this->createDebrisField($player, $coords, new Resources(40000, 20000, 0, 0));

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 8)
                ->where('galaxy_to', $coords->galaxy)
                ->where('system_to', $coords->system)
                ->where('position_to', $coords->position)
                ->count(),
            'Unreported debris is not the bot\'s business.',
        );
    }

    public function testStaleSalvageReportIsNotTrusted(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 2);
        $home->addResources(new Resources(0, 0, 60000, 0));

        $coords = $this->freeCoordinate($player);
        $this->createDebrisField($player, $coords, new Resources(40000, 20000, 0, 0));
        $this->createBattleReport(
            $bot,
            $coords,
            ['metal' => 40000, 'crystal' => 20000, 'deuterium' => 0],
            12,
        );

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 8)
                ->where('position_to', $coords->position)
                ->count(),
            'Decay and vultures had 12 hours; the salvage TTL is shorter.',
        );
    }

    public function testSalvagesDebrisFromOwnSpyReport(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 2);
        $home->addResources(new Resources(0, 0, 60000, 0));

        $target = $this->createSpiedForeignTarget($player);
        $this->createDebrisField(
            $player,
            new Coordinate((int) $target->galaxy, (int) $target->system, (int) $target->planet),
            new Resources(30000, 15000, 0, 0),
        );

        $this->playOnce($bot);

        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 8)
            ->where('galaxy_to', $target->galaxy)
            ->where('system_to', $target->system)
            ->where('position_to', $target->planet)
            ->first();

        $this->assertNotNull($mission, 'A spy report that saw the field is fresh enough intel too.');
    }

    public function testRichestReportedFieldGoesFirst(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 1);
        $home->addResources(new Resources(0, 0, 60000, 0));

        $poor = $this->freeCoordinate($player);
        $this->createDebrisField($player, $poor, new Resources(8000, 4000, 0, 0));
        $this->createBattleReport($bot, $poor, ['metal' => 8000, 'crystal' => 4000, 'deuterium' => 0]);

        $rich = $this->freeCoordinate($player);
        $this->createDebrisField($player, $rich, new Resources(60000, 20000, 0, 0));
        $this->createBattleReport($bot, $rich, ['metal' => 60000, 'crystal' => 20000, 'deuterium' => 0]);

        $this->playOnce($bot);

        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 8)
            ->where('galaxy_to', $rich->galaxy)
            ->where('system_to', $rich->system)
            ->where('position_to', $rich->position)
            ->first();

        $this->assertNotNull($mission, 'One recycler, two wrecks: the big one first.');
    }

    public function testOwnDebrisGoesBeforeAFartherRichField(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 1);
        $home->addResources(new Resources(0, 0, 60000, 0));

        // A modest field sitting on the bot's own planet...
        $this->createDebrisField($player, $home->getPlanetCoordinates(), new Resources(20000, 10000, 0, 0));

        // ...and a richer one elsewhere that only the battle report vouches
        // for. One recycler, one mission per visit: the own yard wins.
        $rich = $this->freeCoordinate($player);
        $this->createDebrisField($player, $rich, new Resources(60000, 20000, 0, 0));
        $this->createBattleReport($bot, $rich, ['metal' => 60000, 'crystal' => 20000, 'deuterium' => 0]);

        $this->playOnce($bot);

        $ownMission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 8)
            ->where('planet_id_from', $home->getPlanetId())
            ->where('position_to', $home->getPlanetCoordinates()->position)
            ->first();

        $this->assertNotNull($ownMission, 'Own yard first: the home wreck is cleared before any travel run.');

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 8)
                ->where('position_to', $rich->position)
                ->count(),
            'The richer far field waits for the next visit.',
        );
    }

    public function testMoonRecyclersHarvestTheirOrbit(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addResources(new Resources(0, 0, 60000, 0));

        $moon = resolve(PlanetServiceFactory::class)->createMoonForPlanet($home, 150000, 100);
        $moon->addUnit('recycler', 1);
        $moon->addResources(new Resources(0, 0, 60000, 0));

        $this->createDebrisField($player, $home->getPlanetCoordinates(), new Resources(40000, 20000, 0, 0));

        $this->playOnce($bot);

        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 8)
            ->where('planet_id_from', $moon->getPlanetId())
            ->where('position_to', $home->getPlanetCoordinates()->position)
            ->first();

        $this->assertNotNull($mission, 'Recyclers parked on the moon orbit their own debris field.');
    }

    public function testForgetsTheRecyclingVisit(): void
    {
        config(['bots.recycle.forget_chance' => 1.0]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 2);
        $home->addResources(new Resources(0, 0, 60000, 0));

        $this->createDebrisField($player, $home->getPlanetCoordinates(), new Resources(40000, 20000, 0, 0));

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 8)->count(),
            'A forced forget roll must leave every field standing.',
        );
    }

    public function testBattleWreckageIsNeverForgotten(): void
    {
        // Force the forget roll to always fire — but a fresh battle report
        // vouches for the wreckage the bot's own fleet made, so the harvest
        // still goes. The bot never forgets a fight it just won or lost.
        config(['bots.recycle.forget_chance' => 1.0]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 2);
        $home->addResources(new Resources(0, 0, 60000, 0));

        $coords = $this->freeCoordinate($player);
        $this->createDebrisField($player, $coords, new Resources(40000, 20000, 0, 0));
        $this->createBattleReport($bot, $coords, ['metal' => 40000, 'crystal' => 20000, 'deuterium' => 0]);

        $this->playOnce($bot);

        $this->assertSame(
            1,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 8)->count(),
            'A fresh battle report vouches for the wreckage: recyclers always follow up, win or lose.',
        );
    }

    public function testStandingCorpsTricklesInPeacetime(): void
    {
        config([
            'bots.recycle.corps_target' => 2,
            'bots.recycle.corps_build_chance' => 1.0,
        ]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // Meet the recycler build requirements so the queue order is real.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('shipyard')->id, 4);
        $player->setResearchLevel('combustion_drive', 6);
        $player->setResearchLevel('shielding_technology', 2);
        $home->addResources(new Resources(200000, 200000, 200000, 0));

        $this->playOnce($bot);

        $this->assertGreaterThanOrEqual(
            1,
            UnitQueue::where('planet_id', $home->getPlanetId())
                ->where('object_id', ObjectService::getObjectByMachineName('recycler')->id)
                ->count(),
            'A peacetime bot keeps a small salvage corps on order.',
        );
    }

    public function testIncomingAttackParksHomeRecyclers(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 2);
        $home->addResources(new Resources(0, 0, 60000, 0));

        $this->createDebrisField($player, $home->getPlanetCoordinates(), new Resources(40000, 20000, 0, 0));
        $this->createIncomingThreat($home, 150);

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 8)->count(),
            'Recyclers loiter while an attack fleet inbound — they park instead.',
        );
    }

    public function testRecyclersEvacuateWithTheSavedFleet(): void
    {
        config(['bots.war.save_fleet.attempt_chance' => 1.0]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 20);
        $home->addUnit('recycler', 3);
        $home->addResources(new Resources(0, 0, 50000, 0));

        $this->createIncomingThreat($home, 150);

        $this->playOnce($bot);

        $save = FleetMission::where('user_id', $bot->user_id)
            ->whereIn('mission_type', [3, 15])
            ->where('recycler', '>=', 1)
            ->first();

        $this->assertNotNull($save, 'The salvage fleet flees with the battle fleet.');
    }

    public function testInFlightSalvageIsNotDuplicated(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);

        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 1);
        $home->addResources(new Resources(0, 0, 60000, 0));

        $moon = resolve(PlanetServiceFactory::class)->createMoonForPlanet($home, 150000, 100);
        $moon->addUnit('recycler', 1);

        $coords = $this->freeCoordinate($player);
        $this->createDebrisField($player, $coords, new Resources(120000, 60000, 0, 0));
        $this->createBattleReport($bot, $coords, ['metal' => 120000, 'crystal' => 60000, 'deuterium' => 0]);

        $this->playOnce($bot);
        $this->playOnce($bot);

        $this->assertSame(
            1,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 8)
                ->where('galaxy_to', $coords->galaxy)
                ->where('system_to', $coords->system)
                ->where('position_to', $coords->position)
                ->count(),
            'A wave is already in the air; the moon does not ship a redundant second one.',
        );
    }

    /**
     * The emergency replacement batch is sized to the field, not a flat
     * three: a 12.6k field rides whole in one 20k-hold recycler, so the
     * yard orders exactly one hull.
     */
    public function testEmergencyBatchIsSizedToTheField(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // Meet the recycler build requirements; no recyclers in stock and
        // a field worth a single hold.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('shipyard')->id, 4);
        $player->setResearchLevel('combustion_drive', 6);
        $player->setResearchLevel('shielding_technology', 2);
        $home->addResources(new Resources(200000, 200000, 200000, 0));
        $this->createDebrisField($player, $home->getPlanetCoordinates(), new Resources(12000, 600, 0, 0));

        $this->playOnce($bot);

        $this->assertSame(
            1,
            (int) UnitQueue::where('planet_id', $home->getPlanetId())
                ->where('object_id', ObjectService::getObjectByMachineName('recycler')->id)
                ->where('processed', 0)
                ->sum('object_amount'),
            'A one-hold field must not buy a three-hull batch.',
        );
    }

    /**
     * The rumor mill (fork-original): with the roll pinned on, the bot
     * flies to the richest UNREPORTED live debris field in range — no
     * battle or spy report vouches for it. The poorer field waits.
     */
    public function testPeekRollFliesToTheRichestUnreportedField(): void
    {
        config([
            'bots.recycle.peek_chance' => 1.0,
            'bots.recycle.actions_per_visit' => 1,
        ]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 2);
        $home->addResources(new Resources(0, 0, 60000, 0));

        // The rumor mill reads the live debris table by design, so the
        // test field has to outbid whatever wreckage the live galaxy
        // already holds for the pick to stay deterministic.
        $richestLive = (float) DebrisField::query()
            ->selectRaw('COALESCE(MAX(metal + crystal + deuterium), 0) AS richest')
            ->value('richest');

        $poor = $this->freeCoordinate($player);
        $this->createDebrisField($player, $poor, new Resources(12000, 3000, 0, 0));

        $rich = $this->freeCoordinate($player);
        $this->createDebrisField($player, $rich, new Resources((int) ceil($richestLive) + 50000, 20000, 0, 0));

        $this->playOnce($bot);

        $this->assertNotNull(
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 8)
                ->where('position_to', $rich->position)
                ->first(),
            'The rumor mill must fly to the biggest unreported wreck.',
        );

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 8)
                ->where('position_to', $poor->position)
                ->count(),
            'One mission per visit: the poorer field waits for the next rumor.',
        );
    }

    /**
     * The rumor mill respects the salvage range: a field beyond
     * max_system_distance systems is not "heard" of, however rich.
     */
    public function testPeekRollRespectsTheSystemRange(): void
    {
        config([
            'bots.recycle.peek_chance' => 1.0,
            'bots.recycle.max_system_distance' => 0,
        ]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);
        $home->addUnit('recycler', 2);
        $home->addResources(new Resources(0, 0, 60000, 0));

        // One system over, range pinned to zero: out of bounds.
        $coords = $home->getPlanetCoordinates();
        $far = new Coordinate($coords->galaxy, $coords->system + 1, 5);
        $this->createDebrisField($player, $far, new Resources(80000, 30000, 0, 0));

        $this->playOnce($bot);

        // Position-specific, not "no missions at all": a live field sitting
        // in the bot's own home system is legitimately rumored, but the
        // out-of-range field never is, however rich.
        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 8)
                ->where('system_to', $far->system)
                ->where('position_to', $far->position)
                ->count(),
            'A field beyond the range is not the bot\'s business, reported or rumored.',
        );
    }

    /**
     * With computer-tech headroom (fleet slots) and recyclers to spare,
     * one visit mows several fields — richest first, each wave exactly as
     * large as its field needs.
     */
    public function testMultipleSalvageMissionsShareTheVisit(): void
    {
        config([
            'bots.recycle.actions_per_visit' => 5,
        ]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // Computer tech 1 → two fleet slots; four recyclers, two fields
        // that each ride in a single hold.
        $player->setResearchLevel('computer_technology', 1);
        $home->addUnit('recycler', 4);
        $home->addResources(new Resources(0, 0, 60000, 0));

        $first = $this->freeCoordinate($player);
        $this->createDebrisField($player, $first, new Resources(15000, 5000, 0, 0));
        $this->createBattleReport($bot, $first, ['metal' => 15000, 'crystal' => 5000, 'deuterium' => 0]);

        $second = $this->freeCoordinate($player);
        $this->createDebrisField($player, $second, new Resources(12000, 6000, 0, 0));
        $this->createBattleReport($bot, $second, ['metal' => 12000, 'crystal' => 6000, 'deuterium' => 0]);

        $this->playOnce($bot);

        $missions = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 8)
            ->get();

        $this->assertCount(2, $missions, 'Two wrecks, two slots, four recyclers: both runs fly.');

        foreach ($missions as $mission) {
            $this->assertSame(1, (int) $mission->recycler, 'Each field needs exactly one hold.');
        }
    }

    /**
     * No duplicate salvage runs on own coordinates: while a recycle wave
     * is still in the air over the bot's own planet, the next visit does
     * not ship a second one — the debris sits uncollected until the first
     * wave lands, and the yard must not double-book the same field.
     */
    public function testOwnFieldSalvageIsNotDuplicatedWhileInFlight(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // Two slots so the second visit is not stopped by the fleet-slot
        // rail alone; five recyclers so stock does not mask the gap.
        $player->setResearchLevel('computer_technology', 1);
        $home->addUnit('recycler', 5);
        $home->addResources(new Resources(0, 0, 60000, 0));

        // 40k field: the first visit sends two holds; three recyclers rest.
        $this->createDebrisField($player, $home->getPlanetCoordinates(), new Resources(30000, 10000, 0, 0));

        $this->playOnce($bot);
        $this->playOnce($bot);

        $coords = $home->getPlanetCoordinates();
        $this->assertSame(
            1,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 8)
                ->where('galaxy_to', $coords->galaxy)
                ->where('system_to', $coords->system)
                ->where('position_to', $coords->position)
                ->count(),
            'A wave already in the air over the own yard must not be duplicated.',
        );
    }

    public function testResearchesRecyclerPrereqsAheadOfThePriorityList(): void
    {
        config(['bots.recycle.corps_target' => 2]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // Lab 6 + energy 3 unlock shielding tech, energy 1 unlocks the
        // combustion drive — and both prereqs sit one level short, so the
        // nudge has work to do. The colony gates are open so the nudge is
        // allowed to jump the queue; without it the expansion chain would
        // still lead the research list.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 6);
        $player->setResearchLevel('energy_technology', 3);
        $player->setResearchLevel('impulse_drive', 3);
        $player->setResearchLevel('espionage_technology', 4);
        $player->setResearchLevel('astrophysics', 1);
        $player->setResearchLevel('combustion_drive', 5);
        $player->setResearchLevel('shielding_technology', 1);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        $this->playOnce($bot);

        $queued = DB::table('research_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $combustionId = ObjectService::getResearchObjectByMachineName('combustion_drive')->id;
        $impulseId = ObjectService::getResearchObjectByMachineName('impulse_drive')->id;

        $this->assertContains(
            $combustionId,
            $queued,
            'The salvage corps policy must pull the recycler prereqs to the front of the research list.'
        );
        $this->assertNotContains(
            $impulseId,
            $queued,
            'The nudge outranks the expansion chain while prereqs are missing.'
        );
    }

    public function testCorpsPolicyOffLeavesResearchListAlone(): void
    {
        // setUp pins corps_target to 0 — the nudge must stay out of the way.
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 6);
        $player->setResearchLevel('energy_technology', 3);
        $player->setResearchLevel('combustion_drive', 5);
        $player->setResearchLevel('shielding_technology', 1);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        $this->playOnce($bot);

        $queued = DB::table('research_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $impulseId = ObjectService::getResearchObjectByMachineName('impulse_drive')->id;
        $this->assertContains(
            $impulseId,
            $queued,
            'Without the corps policy the expansion chain leads again.'
        );
    }

    public function testPrereqsMetResumesTheNormalResearchList(): void
    {
        config(['bots.recycle.corps_target' => 2]);

        // 'general' profile: the collector's aggression 0.3 scales the
        // impulse cap down to its current level, which would skip the
        // expansion chain for the wrong reason. General keeps it researchable.
        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // Both prereqs already met and the colony gates open: the nudge must
        // be a no-op and the expansion chain must keep leading.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 6);
        $player->setResearchLevel('energy_technology', 3);
        $player->setResearchLevel('impulse_drive', 3);
        $player->setResearchLevel('espionage_technology', 4);
        $player->setResearchLevel('astrophysics', 1);
        $player->setResearchLevel('combustion_drive', 6);
        $player->setResearchLevel('shielding_technology', 2);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        $this->playOnce($bot);

        $queued = DB::table('research_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $impulseId = ObjectService::getResearchObjectByMachineName('impulse_drive')->id;
        $this->assertContains(
            $impulseId,
            $queued,
            'Once the prereqs are met the expansion chain leads again.'
        );
    }

    public function testCorpsPolicyRaisesTheLabFloorForTheShieldingPrereq(): void
    {
        config(['bots.recycle.corps_target' => 2]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // Colony gates open, combustion and energy met — but the lab sits
        // at 3 and shielding 2 needs lab 6. The highest-research pacing
        // never asks for a lab this high, so without the corps floor the
        // prereq nudge would fall through forever and no recycler could
        // ever be built. Solar plant set high so the power-shortage filter
        // cannot mask the lab candidate.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 3);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 6);
        $player->setResearchLevel('energy_technology', 3);
        $player->setResearchLevel('impulse_drive', 3);
        $player->setResearchLevel('espionage_technology', 4);
        $player->setResearchLevel('astrophysics', 1);
        $player->setResearchLevel('combustion_drive', 6);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        $this->playOnce($bot);

        $queued = DB::table('building_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $this->assertContains(
            ObjectService::getObjectByMachineName('research_lab')->id,
            $queued,
            'The salvage corps lifts the lab floor until the shielding prereq is researchable.'
        );
    }

    public function testCorpsLabFloorWaitsForTheColonyGates(): void
    {
        config(['bots.recycle.corps_target' => 2]);

        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // Same lab shortfall as the positive test, but the colony gates are
        // shut (impulse drive 0) and every research line stays below the
        // level-5 discipline floor: the corps program waits for colonies, so
        // the lab keeps its highest-research pacing — lab 3 suffices for
        // single-digit lines — and no lab order goes in.
        $home->setObjectLevel(ObjectService::getObjectByMachineName('research_lab')->id, 3);
        $home->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 6);
        $player->setResearchLevel('energy_technology', 3);
        $player->setResearchLevel('combustion_drive', 4);
        $home->addResources(new Resources(500_000, 500_000, 200_000, 0));

        $this->playOnce($bot);

        $queued = DB::table('building_queues')
            ->where('planet_id', $home->getPlanetId())
            ->where('processed', 0)
            ->pluck('object_id')
            ->all();

        $this->assertNotContains(
            ObjectService::getObjectByMachineName('research_lab')->id,
            $queued,
            'Without the colony gates the salvage corps does not lift the lab floor.'
        );
    }
}
