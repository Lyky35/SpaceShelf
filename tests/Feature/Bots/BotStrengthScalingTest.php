<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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
 * Strength scaling: a bot's military ambition grows with its general score
 * — the targets multiply by 1 + score / strength_score_scale, for the
 * combat defense bar and the standing fleet alike. A scoreless bot fields
 * the flat targets and rests above them; the stronger and higher-scoring a
 * bot gets, the more defenses and fleets it aims for.
 */
class BotStrengthScalingTest extends IsolatedAccountTestCase
{
    /**
     * Create one bot with the random personality quirks pinned to known
     * values, so defense caps and build orders are deterministic.
     */
    private function createBot(string $profile = 'collector', array $overrides = []): Bot
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => $profile]));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        // Snake_case keys — Personality::fromArray reads defense_bias,
        // military_share and research_drive, not their camelCase twins.
        $personality = $bot->personality;
        $personality['habits'] = [];
        $personality['aggression'] = 0.5;
        $personality['defense_bias'] = 0.5;
        $personality['military_share'] = 0.05;
        $personality['research_drive'] = 0.5;
        $bot->personality = array_merge($personality, $overrides);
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
     * Write a general score for the bot, the way the highscore scheduler
     * would. The brain reads it through PlayerService::getCachedGeneralScore().
     */
    private function giveScore(Bot $bot, int $score): void
    {
        DB::table('highscores')->updateOrInsert(
            ['player_id' => $bot->user_id],
            ['general' => $score],
        );
    }

    /**
     * A bunker world above the flat floor with the depth layer complete:
     * shipyard up, 150 light lasers standing, domes at target, silo raised
     * and the ABM stock full. The only defense work left anywhere is the
     * strength-scaled turret bar. Pinned bias 0.5 puts the flat floor at 60.
     */
    private function prepareBunkerHome(Bot $bot): PlanetService
    {
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        $this->setLevel($home, 'shipyard', 1);
        $player->setResearchLevel('shielding_technology', 2);
        $home->addUnit('light_laser', 150);
        $home->addUnit('small_shield_dome', 2);
        $this->setLevel($home, 'missile_silo', 2);
        $home->addUnit('anti_ballistic_missile', 20);
        $home->addResources(new Resources(1000000, 1000000, 1000000, 0));

        return $home;
    }

    /**
     * Whether the planet has a pending unit build of the given machine name.
     */
    private function unitQueuedOn(PlanetService $planet, string $machineName): bool
    {
        return UnitQueue::where('planet_id', $planet->getPlanetId())
            ->where('object_id', ObjectService::getObjectByMachineName($machineName)->id)
            ->where('processed', 0)
            ->exists();
    }

    /**
     * Whether the planet has any pending unit build at all.
     */
    private function hasPendingUnits(PlanetService $planet): bool
    {
        return UnitQueue::where('planet_id', $planet->getPlanetId())
            ->where('processed', 0)
            ->exists();
    }

    /**
     * The defense bar rides the score: a scoreless world above its flat
     * floor rests, but once the score multiplies the bar over the stock it
     * holds, the yard orders another turret batch.
     */
    public function testDefenseBarScalesWithScore(): void
    {
        $bot = $this->createBot('collector');
        $home = $this->prepareBunkerHome($bot);

        // No score: the bar sits at the flat floor (60), far below the 150
        // the world already holds — the yard rests.
        $this->playOnce($bot);
        $this->assertFalse(
            $this->unitQueuedOn($home, 'rocket_launcher'),
            'A scoreless world above its flat floor must rest.',
        );

        // 300k score at the default 100k scale: the multiplier is 4x, the
        // bar rises to 240 — over the 150 held, so the yard keeps building.
        $this->giveScore($bot, 300_000);
        $this->playOnce($bot);
        $this->assertTrue(
            $this->unitQueuedOn($home, 'rocket_launcher'),
            'A higher score must lift the defense bar over the stock held.',
        );
    }

    /**
     * The depth layer keeps its turn above the floor: domes and ABMs are a
     * one-off turtle build at the flat floor, and the scaled bar must not
     * starve them out.
     */
    public function testDepthStillTakesItsTurnAboveTheFloor(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // Above the floor, but no domes and no silo: depth is owed.
        $this->setLevel($home, 'shipyard', 1);
        $player->setResearchLevel('shielding_technology', 2);
        $home->addUnit('light_laser', 150);
        $home->addResources(new Resources(1000000, 1000000, 1000000, 0));

        $this->playOnce($bot);

        $this->assertTrue(
            $this->unitQueuedOn($home, 'small_shield_dome'),
            'The scaled bar must not starve the dome layer at the flat floor.',
        );
    }

    /**
     * The moon garrison rides the same scaled bar (half of it): a moon above
     * the flat half-garrison keeps garrisoning once its score lifts the bar.
     */
    public function testMoonGarrisonScalesWithScore(): void
    {
        $bot = $this->createBot('collector');
        $player = $this->reloadPlayer($bot);
        $moon = resolve(PlanetServiceFactory::class)->createMoonForPlanet(
            $this->homePlanet($player),
            150000,
            100,
        );

        // Facility line complete. The pinned floor is 60, so the flat
        // half-garrison target was 30 — the 40 launchers on the moon are
        // above it, but below the 4x-scaled half (120).
        $this->setLevel($moon, 'lunar_base', 3);
        $this->setLevel($moon, 'sensor_phalanx', 1);
        $this->setLevel($moon, 'robot_factory', 2);
        $this->setLevel($moon, 'shipyard', 2);
        $moon->addUnit('rocket_launcher', 40);
        $moon->addResources(new Resources(2000000, 2000000, 1000000, 0));

        // Scoreless: the flat half-garrison (30) is covered — the moon rests.
        $this->playOnce($bot);
        $this->assertFalse(
            $this->hasPendingUnits($moon),
            'A scoreless moon above its flat half-garrison must rest.',
        );

        // 300k score: the bar quadruples, the half-garrison rises to 120 —
        // over the 40 held, so the moon garrisons again.
        $this->giveScore($bot, 300_000);
        $this->playOnce($bot);
        $this->assertTrue(
            $this->hasPendingUnits($moon),
            'A higher score must lift the moon garrison bar over the stock held.',
        );
    }

    /**
     * The standing fleet target scales with the score too: 25 fighters cover
     * the flat target (200 value × 0.05 share × 2 starting planets = 20),
     * but a 4x score pushes the target to 80 and the yard fields another
     * batch. The defense bias is pinned below the build floor so the unit
     * queue can only ever carry fleet-mix hulls.
     */
    public function testFleetTargetScalesWithScore(): void
    {
        $bot = $this->createBot('general', ['defense_bias' => 0.1]);
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // A young yard: shipyard 2 fields light fighters (combustion 1).
        $this->setLevel($home, 'shipyard', 2);
        $player->setResearchLevel('combustion_drive', 1);
        $home->addUnit('light_fighter', 25);
        $home->addResources(new Resources(500000, 300000, 100000, 0));

        // Scoreless: the flat target (20) is covered — no fleet batch.
        $this->playOnce($bot);
        $this->assertFalse(
            $this->hasPendingUnits($home),
            'A scoreless bot above its flat fleet target must rest.',
        );

        // 300k score: the target quadruples to 80 — the yard fields again.
        $this->giveScore($bot, 300_000);
        $this->playOnce($bot);
        $this->assertTrue(
            $this->hasPendingUnits($home),
            'A higher score must lift the fleet target over the stock held.',
        );
    }
}
