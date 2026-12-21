<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use OGame\Bots\Brain\BotBrain;
use OGame\Bots\Brain\SnapshotBuilder;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\Alliance;
use OGame\Models\AllianceMember;
use OGame\Models\Bot;
use OGame\Models\Enums\PlanetType;
use OGame\Models\EspionageReport;
use OGame\Models\FleetMission;
use OGame\Models\FleetUnion;
use OGame\Models\FleetUnionInvite;
use OGame\Models\Highscore;
use OGame\Models\Message;
use OGame\Models\Planet;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Models\User;
use OGame\Models\UserTech;
use OGame\Services\AllianceService;
use OGame\Services\FleetUnionService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use Tests\IsolatedAccountTestCase;

/**
 * D-10 ally cooperation (docs/DIPLOMACY-PLAN.md, fork-original best-effort
 * — NOT documented upstream): bots garrison attacked alliance mates with
 * ACS Defend holds that arrive before the attackers do, officers wrap
 * their raids into fleet unions with reach-filtered invites, and invited
 * mates answer later heartbeats with union attacks when their ETA fits.
 */
class BotAllyCooperationTest extends IsolatedAccountTestCase
{
    /**
     * The salvage-first raid gate (bots.war.salvage_first) is pinned off:
     * these officer-raid and union baselines assume the raid loop runs un
     * gated. The gate is exercised in BotWarAITest.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['bots.war.salvage_first.enabled' => false]);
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
     * Create a foreign player whose planet sits at a free position in the
     * bot's home system, so the war policy's range scan finds it.
     *
     * @return array{PlanetService, int} Target planet plus its owner's id.
     */
    private function createForeignTarget(PlayerService $bot): array
    {
        $foreignUser = User::factory()->create();
        UserTech::factory()->create(['user_id' => $foreignUser->id]);

        $planet = $this->createColonyNear($foreignUser->id, $this->firstCoordinate($bot));

        $target = resolve(PlanetServiceFactory::class)->makeForPlayer(
            resolve(PlayerServiceFactory::class)->make($foreignUser->id),
            $planet->id,
        );

        return [$target, $foreignUser->id];
    }

    /**
     * Any owned coordinate of a player (for system-local placements).
     */
    private function firstCoordinate(PlayerService $player): Coordinate
    {
        foreach ($player->planets->allPlanets() as $planet) {
            return $planet->getPlanetCoordinates();
        }

        $this->fail('Player has no planets.');
    }

    /**
     * Create a planet owned by $userId at a free position inside the system
     * around $near.
     */
    private function createColonyNear(int $userId, Coordinate $near): Planet
    {
        $position = null;
        for ($candidate = 1; $candidate <= 15; $candidate++) {
            $occupied = Planet::where('galaxy', $near->galaxy)
                ->where('system', $near->system)
                ->where('planet', $candidate)
                ->exists();

            if (!$occupied) {
                $position = $candidate;
                break;
            }
        }

        $this->assertNotNull($position, 'No free position in the system for a colony planet.');

        return Planet::factory()->create([
            'user_id' => $userId,
            'galaxy' => $near->galaxy,
            'system' => $near->system,
            'planet' => $position,
            'time_last_update' => (int) Date::now()->timestamp,
        ]);
    }

    /**
     * Found an alliance around $founderUserId and add the given members.
     *
     * @param array<int, int> $memberUserIds
     */
    private function makeAlliance(int $founderUserId, array $memberUserIds): Alliance
    {
        $alliance = resolve(AllianceService::class)->createAlliance(
            $founderUserId,
            'ACO' . substr(md5((string) mt_rand()), 0, 5),
            'Ally Co-op ' . substr(md5((string) rand()), 0, 6)
        );

        foreach ($memberUserIds as $memberUserId) {
            AllianceMember::create([
                'alliance_id' => $alliance->id,
                'user_id' => $memberUserId,
                'rank_id' => null,
                'joined_at' => now(),
            ]);

            $member = User::find($memberUserId);
            if ($member !== null) {
                $member->alliance_id = $alliance->id;
                $member->save();
            }
        }

        return $alliance;
    }

    /**
     * Seed general highscore numbers for a user.
     */
    private function setScore(int $userId, int $general): void
    {
        $row = Highscore::query()->where('player_id', $userId)->first();

        if ($row === null) {
            Highscore::forceCreate(['player_id' => $userId, 'general' => $general]);

            return;
        }

        $row->general = $general;
        $row->save();
    }

    /**
     * Fake a fresh espionage report the bot owns so raids see the loot.
     */
    private function createSpyIntel(PlayerService $spy, PlanetService $target, array $resources): void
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
            'ships' => [],
            'defense' => [],
            'player_info' => [],
        ]);

        Message::forceCreate([
            'user_id' => $spy->getId(),
            'key' => 'espionage_report',
            'espionage_report_id' => $report->id,
        ]);
    }

    /**
     * Pin all raid participants into one score band so targeting accepts them.
     *
     * @param array<int, int> $userIds
     */
    private function pinScores(array $userIds, int $general = 50000): void
    {
        foreach ($userIds as $userId) {
            $this->setScore($userId, $general);
        }
    }

    /**
     * Fake an inbound attack from a fresh foreign attacker on $planet.
     */
    private function createIncomingThreat(PlanetService $planet, int $units, int $arrivalDelay): FleetMission
    {
        $attackerUser = User::factory()->create();
        UserTech::factory()->create(['user_id' => $attackerUser->id]);

        $coords = $planet->getPlanetCoordinates();
        $now = (int) Date::now()->timestamp;

        return FleetMission::forceCreate([
            'user_id' => $attackerUser->id,
            'mission_type' => 1,
            'planet_id_to' => $planet->getPlanetId(),
            'galaxy_to' => $coords->galaxy,
            'system_to' => $coords->system,
            'position_to' => $coords->position,
            'type_to' => PlanetType::Planet->value,
            'time_departure' => $now,
            'time_arrival' => $now + $arrivalDelay,
            'processed' => 0,
            'canceled' => 0,
            'light_fighter' => $units,
        ]);
    }

    /**
     * Reduce a bot to its home planet so strike launches are deterministic.
     */
    private function reduceToHomePlanet(PlayerService $player): PlanetService
    {
        $home = $this->homePlanet($player);
        Planet::where('user_id', $player->getId())->where('id', '!=', $home->getPlanetId())->delete();

        return $home;
    }

    public function testGarrisonsAttackedAllianceMate(): void
    {
        config([
            'bots.war.raid_probability_scale' => 0.0,
            'bots.war.save_fleet.attempt_chance' => 0.0,
        ]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $home = $this->reduceToHomePlanet($player);

        $ally = User::factory()->create();
        UserTech::factory()->create(['user_id' => $ally->id]);
        $this->makeAlliance((int) $bot->user_id, [(int) $ally->id]);

        $allyColony = $this->createColonyNear((int) $ally->id, $home->getPlanetCoordinates());
        $allyPlanet = resolve(PlanetServiceFactory::class)->make((int) $allyColony->id, true);
        $this->assertNotNull($allyPlanet);

        $attacker = $this->createIncomingThreat($allyPlanet, 150, 7200);

        $home->addUnit('light_fighter', 20);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $allyPlanet->getPlanetCoordinates();
        $garrison = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 5)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($garrison, 'An attacked alliance mate must draw an ACS Defend garrison.');
        $this->assertGreaterThanOrEqual(5, (int) $garrison->light_fighter);
        $this->assertSame(12 * 3600, (int) $garrison->time_holding, 'The garrison parks for the configured hold.');

        $physicalArrival = (int) $garrison->time_arrival - (int) $garrison->time_holding;
        $this->assertLessThanOrEqual(
            (int) $attacker->time_arrival,
            $physicalArrival,
            'The garrison must be on the ground before the attackers land.',
        );
    }

    public function testNoGarrisonWhenFleetWouldArriveTooLate(): void
    {
        config([
            'bots.war.raid_probability_scale' => 0.0,
            'bots.war.save_fleet.attempt_chance' => 0.0,
        ]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $home = $this->reduceToHomePlanet($player);

        $ally = User::factory()->create();
        UserTech::factory()->create(['user_id' => $ally->id]);
        $this->makeAlliance((int) $bot->user_id, [(int) $ally->id]);

        $allyColony = $this->createColonyNear((int) $ally->id, $home->getPlanetCoordinates());
        $allyPlanet = resolve(PlanetServiceFactory::class)->make((int) $allyColony->id, true);
        $this->assertNotNull($allyPlanet);

        // Attacker lands long before the slowest hold-speed garrison could
        // cross even one system — the battle is lost before we launch.
        $this->createIncomingThreat($allyPlanet, 150, 300);

        $home->addUnit('light_fighter', 20);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 5)->count(),
            'A garrison that would arrive after the attackers must not be dispatched.',
        );
    }

    public function testNoGarrisonForNonAlliancePlayer(): void
    {
        config([
            'bots.war.raid_probability_scale' => 0.0,
            'bots.war.save_fleet.attempt_chance' => 0.0,
        ]);

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $home = $this->reduceToHomePlanet($player);

        $victim = User::factory()->create();
        UserTech::factory()->create(['user_id' => $victim->id]);

        $victimColony = $this->createColonyNear((int) $victim->id, $home->getPlanetCoordinates());
        $victimPlanet = resolve(PlanetServiceFactory::class)->make((int) $victimColony->id, true);
        $this->assertNotNull($victimPlanet);

        $this->createIncomingThreat($victimPlanet, 150, 7200);

        $home->addUnit('light_fighter', 20);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $bot->user_id)->where('mission_type', 5)->count(),
            'Only alliance mates get garrisoned.',
        );
    }

    public function testRaidLeaderFormsUnionAndInvitesReachableAlly(): void
    {
        config([
            'bots.war.raid_probability_scale' => 1.5,
            'bots.war.save_fleet.attempt_chance' => 0.0,
            'bots.war.garrison.enabled' => false,
        ]);

        $leader = $this->createBot('general');
        $leaderPlayer = $this->reloadPlayer($leader);
        $ally = $this->createBot('general');
        $slowAlly = $this->createBot('general');

        // A shipless alliance mate can never catch a union window.
        Planet::where('user_id', $slowAlly->user_id)->delete();

        $this->makeAlliance((int) $leader->user_id, [(int) $ally->user_id, (int) $slowAlly->user_id]);

        [$target, $targetUserId] = $this->createForeignTarget($leaderPlayer);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->pinScores([(int) $leader->user_id, (int) $ally->user_id, (int) $slowAlly->user_id, $targetUserId]);
        $this->createSpyIntel($leaderPlayer, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($leaderPlayer);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        // Ally strike fleet in the same system as the raid target.
        $allyColony = $this->createColonyNear((int) $ally->user_id, $target->getPlanetCoordinates());
        $allyPlanet = resolve(PlanetServiceFactory::class)->make((int) $allyColony->id, true);
        $this->assertNotNull($allyPlanet);
        $allyPlanet->addUnit('light_fighter', 100);
        $allyPlanet->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($leader);

        $coords = $target->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $leader->user_id)
            ->where('mission_type', 2)
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->first();

        $this->assertNotNull($mission, 'An officer raid must be converted into an ACS attack union.');

        $union = FleetUnion::query()->where('user_id', $leader->user_id)->first();
        $this->assertNotNull($union, 'Expected the fleet union row.');
        $this->assertSame((int) $union->id, (int) $mission->union_id);

        $this->assertNotNull(
            FleetUnionInvite::query()->where('fleet_union_id', $union->id)->where('user_id', $ally->user_id)->first(),
            'The reachable ally must be invited to the union.',
        );

        $this->assertNull(
            FleetUnionInvite::query()->where('fleet_union_id', $union->id)->where('user_id', $slowAlly->user_id)->first(),
            'An ally that cannot reach the window must not be invited.',
        );
    }

    public function testLowAggressionOfficerNeverLeadsAUnion(): void
    {
        config([
            'bots.war.raid_probability_scale' => 1.5,
            'bots.war.save_fleet.attempt_chance' => 0.0,
            'bots.war.garrison.enabled' => false,
            'bots.war.acs.min_aggression_lead' => 1.5,
        ]);

        $leader = $this->createBot('general');
        $leaderPlayer = $this->reloadPlayer($leader);

        [$target, $targetUserId] = $this->createForeignTarget($leaderPlayer);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->pinScores([(int) $leader->user_id, $targetUserId]);
        $this->createSpyIntel($leaderPlayer, $target, [
            'metal' => 150000,
            'crystal' => 90000,
            'deuterium' => 0,
        ]);

        $home = $this->homePlanet($leaderPlayer);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($leader);

        $coords = $target->getPlanetCoordinates();

        $this->assertSame(
            0,
            FleetUnion::query()->where('user_id', $leader->user_id)->count(),
            'Below the lead-aggression gate the bot raids solo.',
        );

        $this->assertNotNull(
            FleetMission::where('user_id', $leader->user_id)
                ->where('mission_type', 1)
                ->where('galaxy_to', $coords->galaxy)
                ->where('system_to', $coords->system)
                ->where('position_to', $coords->position)
                ->first(),
            'The plain attack itself must still fly.',
        );
    }

    public function testInvitedAllyJoinsUnionOnLaterHeartbeat(): void
    {
        config([
            'bots.war.raid_probability_scale' => 0.0,
            'bots.war.save_fleet.attempt_chance' => 0.0,
            'bots.war.garrison.enabled' => false,
        ]);

        $leader = $this->createBot('general');
        $leaderPlayer = $this->reloadPlayer($leader);
        $ally = $this->createBot('general');

        $this->makeAlliance((int) $leader->user_id, [(int) $ally->user_id]);

        [$target, $targetUserId] = $this->createForeignTarget($leaderPlayer);
        $targetCoords = $target->getPlanetCoordinates();

        // The leader's attack already flies and forms a union.
        $leaderHome = $this->homePlanet($leaderPlayer);
        $leaderCoords = $leaderHome->getPlanetCoordinates();
        $now = (int) Date::now()->timestamp;

        $leaderMission = FleetMission::forceCreate([
            'user_id' => $leader->user_id,
            'mission_type' => 1,
            'planet_id_from' => $leaderHome->getPlanetId(),
            'galaxy_from' => $leaderCoords->galaxy,
            'system_from' => $leaderCoords->system,
            'position_from' => $leaderCoords->position,
            'type_from' => PlanetType::Planet->value,
            'planet_id_to' => $target->getPlanetId(),
            'galaxy_to' => $targetCoords->galaxy,
            'system_to' => $targetCoords->system,
            'position_to' => $targetCoords->position,
            'type_to' => PlanetType::Planet->value,
            'time_departure' => $now,
            'time_arrival' => $now + 3600,
            'processed' => 0,
            'canceled' => 0,
            'light_fighter' => 50,
        ]);

        $union = resolve(FleetUnionService::class)->createUnion($leaderMission);
        FleetUnionInvite::create([
            'fleet_union_id' => $union->id,
            'user_id' => (int) $ally->user_id,
        ]);

        // Ally strike fleet inside the target system — comfortable arrival.
        $allyColony = $this->createColonyNear((int) $ally->user_id, $targetCoords);
        $allyPlanet = resolve(PlanetServiceFactory::class)->make((int) $allyColony->id, true);
        $this->assertNotNull($allyPlanet);
        $allyPlanet->addUnit('light_fighter', 100);
        $allyPlanet->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($ally);

        $joined = FleetMission::where('user_id', $ally->user_id)
            ->where('mission_type', 2)
            ->where('galaxy_to', $targetCoords->galaxy)
            ->where('system_to', $targetCoords->system)
            ->where('position_to', $targetCoords->position)
            ->first();

        $this->assertNotNull($joined, 'The invited ally must attack the union target as an ACS fleet.');
        $this->assertSame((int) $union->id, (int) $joined->union_id);
        $this->assertGreaterThanOrEqual(2, (int) $joined->union_slot);

        $union->refresh();
        $this->assertSame(
            (int) $union->time_arrival,
            (int) $joined->time_arrival,
            'The joining fleet syncs to the union arrival time.',
        );
    }

    public function testTooSlowAllyDoesNotChaseAClosedUnionWindow(): void
    {
        config([
            'bots.war.raid_probability_scale' => 0.0,
            'bots.war.save_fleet.attempt_chance' => 0.0,
            'bots.war.garrison.enabled' => false,
        ]);

        $leader = $this->createBot('general');
        $leaderPlayer = $this->reloadPlayer($leader);
        $ally = $this->createBot('general');

        $this->makeAlliance((int) $leader->user_id, [(int) $ally->user_id]);

        [$target, $targetUserId] = $this->createForeignTarget($leaderPlayer);
        $targetCoords = $target->getPlanetCoordinates();

        $leaderHome = $this->homePlanet($leaderPlayer);
        $leaderCoords = $leaderHome->getPlanetCoordinates();
        $now = (int) Date::now()->timestamp;

        // Union lands in two minutes: no freshly dispatched attack fleet
        // from another planet can arrive inside the delay window.
        $leaderMission = FleetMission::forceCreate([
            'user_id' => $leader->user_id,
            'mission_type' => 1,
            'planet_id_from' => $leaderHome->getPlanetId(),
            'galaxy_from' => $leaderCoords->galaxy,
            'system_from' => $leaderCoords->system,
            'position_from' => $leaderCoords->position,
            'type_from' => PlanetType::Planet->value,
            'planet_id_to' => $target->getPlanetId(),
            'galaxy_to' => $targetCoords->galaxy,
            'system_to' => $targetCoords->system,
            'position_to' => $targetCoords->position,
            'type_to' => PlanetType::Planet->value,
            'time_departure' => $now,
            'time_arrival' => $now + 120,
            'processed' => 0,
            'canceled' => 0,
            'light_fighter' => 50,
        ]);

        $union = resolve(FleetUnionService::class)->createUnion($leaderMission);
        FleetUnionInvite::create([
            'fleet_union_id' => $union->id,
            'user_id' => (int) $ally->user_id,
        ]);

        $allyColony = $this->createColonyNear((int) $ally->user_id, $targetCoords);
        $allyPlanet = resolve(PlanetServiceFactory::class)->make((int) $allyColony->id, true);
        $this->assertNotNull($allyPlanet);
        $allyPlanet->addUnit('light_fighter', 100);
        $allyPlanet->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($ally);

        $this->assertSame(
            0,
            FleetMission::where('user_id', $ally->user_id)->whereIn('mission_type', [1, 2])->count(),
            'A fleet that could never make the window must not even launch.',
        );

        $this->assertNotNull(
            FleetUnionInvite::query()->where('fleet_union_id', $union->id)->where('user_id', $ally->user_id)->first(),
            'The invite stays until the union itself is gone.',
        );
    }
}
