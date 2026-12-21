<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use OGame\Bots\Brain\BotBrain;
use OGame\Bots\Brain\SnapshotBuilder;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\AllianceMember;
use OGame\Models\Bot;
use OGame\Models\Enums\PlanetType;
use OGame\Models\EspionageReport;
use OGame\Models\FleetMission;
use OGame\Models\Highscore;
use OGame\Models\Message;
use OGame\Models\Planet;
use OGame\Models\Resources;
use OGame\Models\User;
use OGame\Models\UserTech;
use OGame\Services\AllianceService;
use OGame\Services\DiplomacyService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use Tests\IsolatedAccountTestCase;

/**
 * Diplomacy awareness of the war policy (docs/DIPLOMACY-PLAN.md step D-3):
 * accounts at war get scouted and raided first, alliance mates are never
 * targeted, and wars shorten the retarget cooldown. Fleet rows only —
 * combat outcomes are never asserted (AGENTS.md).
 */
class BotDiplomacyAITest extends IsolatedAccountTestCase
{
    /**
     * The salvage-first raid gate (bots.war.salvage_first) is pinned off:
     * these war-targeting baselines assume the raid loop runs un gated.
     * The gate is exercised in BotWarAITest.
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
     * Run the brain exactly once against the bot's current state.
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
     * The bot's lowest-id planet (used as the strike origin in war tests).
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

    private function setScore(int $userId, int $general): void
    {
        $row = Highscore::where('player_id', $userId)->first();
        if ($row === null) {
            Highscore::forceCreate(['player_id' => $userId, 'general' => $general]);

            return;
        }

        $row->general = $general;
        $row->save();
    }

    /**
     * Fake a fresh espionage report the bot owns.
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
     * Force the raid probability roll so the profile always attempts a raid.
     */
    private function forceRaidRoll(): void
    {
        config(['bots.war.raid_probability_scale' => 1.5]);
    }

    /**
     * Test that a war partner is raided before a wealthier neutral target
     * in the same system (war partition sorts ahead of the shuffle).
     */
    public function testRaidsWarPartnerOverWealthierNeutral(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$neutral, $neutralUserId] = $this->createForeignTarget($player);
        [$enemy, $enemyUserId] = $this->createForeignTarget($player);

        $neutral->addResources(new Resources(150000, 90000, 0, 0));
        $enemy->addResources(new Resources(60000, 40000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($neutralUserId, 50000);
        $this->setScore($enemyUserId, 50000);

        $this->createSpyIntel($player, $neutral, ['metal' => 150000, 'crystal' => 90000, 'deuterium' => 0]);
        $this->createSpyIntel($player, $enemy, ['metal' => 60000, 'crystal' => 40000, 'deuterium' => 0]);

        resolve(DiplomacyService::class)->declareWar((int) $bot->user_id, $enemyUserId);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $enemyCoords = $enemy->getPlanetCoordinates();
        $mission = FleetMission::where('user_id', $bot->user_id)
            ->where('mission_type', 1)
            ->where('galaxy_to', $enemyCoords->galaxy)
            ->where('system_to', $enemyCoords->system)
            ->where('position_to', $enemyCoords->position)
            ->first();

        $this->assertNotNull($mission, 'Expected the war partner to be raided ahead of the richer neutral.');
    }

    /**
     * Test that alliance mates are never scouted or raided.
     */
    public function testNeverTargetsAllianceMate(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, ['metal' => 150000, 'crystal' => 90000, 'deuterium' => 0]);

        // Put the target in the bot's alliance.
        $allianceService = resolve(AllianceService::class);
        $alliance = $allianceService->createAlliance((int) $bot->user_id, 'BOT' . rand(1000, 9999), 'Bot Alliance');
        AllianceMember::create(['alliance_id' => $alliance->id, 'user_id' => $targetUserId]);
        $targetUser = User::find($targetUserId);
        $this->assertNotNull($targetUser);
        $targetUser->alliance_id = $alliance->id;
        $targetUser->save();

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addUnit('espionage_probe', 10);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $this->playOnce($bot);

        $coords = $target->getPlanetCoordinates();
        $missions = FleetMission::where('user_id', $bot->user_id)
            ->whereIn('mission_type', [1, 6])
            ->where('galaxy_to', $coords->galaxy)
            ->where('system_to', $coords->system)
            ->where('position_to', $coords->position)
            ->count();

        $this->assertSame(0, $missions, 'Alliance mates must never be attacked or spied on.');
    }

    /**
     * Test that a war partner outside the shortened 4 h war cooldown is
     * re-raided even while the regular 12 h cooldown is still running.
     */
    public function testWarPartnerRetargetsAfterShortCooldown(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, ['metal' => 150000, 'crystal' => 90000, 'deuterium' => 0]);

        resolve(DiplomacyService::class)->declareWar((int) $bot->user_id, $targetUserId);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

        $homeCoords = $home->getPlanetCoordinates();
        $targetCoords = $target->getPlanetCoordinates();
        $now = (int) Date::now()->timestamp;

        // A completed raid 6 hours ago: inside the regular 12 h cooldown,
        // outside the 4 h war retarget window.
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
            'time_departure' => $now - 21600,
            'time_arrival' => $now - 20000,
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
            'time_departure' => $now - 20000,
            'time_arrival' => $now - 10800,
            'processed' => 1,
            'canceled' => 0,
            'light_fighter' => 100,
        ]);

        $this->playOnce($bot);

        $this->assertGreaterThan(
            1,
            FleetMission::where('user_id', $bot->user_id)
                ->where('mission_type', 1)
                ->where('galaxy_to', $targetCoords->galaxy)
                ->where('system_to', $targetCoords->system)
                ->where('position_to', $targetCoords->position)
                ->count(),
            'A war partner inside the regular cooldown but outside the war retarget window must be re-raided.',
        );
    }

    /**
     * Control for the cooldown override: the same 6 h-old raid against a
     * neutral target must stay blocked by the regular cooldown.
     */
    public function testNeutralRespectsRegularCooldown(): void
    {
        $this->forceRaidRoll();

        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);

        [$target, $targetUserId] = $this->createForeignTarget($player);
        $target->addResources(new Resources(150000, 90000, 0, 0));

        $this->setScore((int) $bot->user_id, 50000);
        $this->setScore($targetUserId, 50000);
        $this->createSpyIntel($player, $target, ['metal' => 150000, 'crystal' => 90000, 'deuterium' => 0]);

        $home = $this->homePlanet($player);
        $home->addUnit('light_fighter', 200);
        $home->addResources(new Resources(0, 0, 100000, 0));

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
            'time_departure' => $now - 21600,
            'time_arrival' => $now - 20000,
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
            'time_departure' => $now - 20000,
            'time_arrival' => $now - 10800,
            'processed' => 1,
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
            'Neutral targets stay behind the regular raid cooldown.',
        );
    }
}
