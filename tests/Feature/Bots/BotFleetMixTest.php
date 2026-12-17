<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use OGame\Bots\Brain\BotBrain;
use OGame\Bots\Brain\SnapshotBuilder;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\Bot;
use OGame\Models\Resources;
use OGame\Models\UnitQueue;
use OGame\Services\ObjectService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use Tests\IsolatedAccountTestCase;

/**
 * War texture: the standing fleet grows into a hull mix instead of a wall of
 * identical light fighters, once the research and shipyard unlock the
 * heavier hulls.
 */
class BotFleetMixTest extends IsolatedAccountTestCase
{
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
     * The bot's home planet: always the lowest planet id.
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
     * Give a planet a level of the given object.
     */
    private function setPlanetLevel(PlanetService $planet, string $machineName, int $level): void
    {
        $planet->setObjectLevel(ObjectService::getObjectByMachineName($machineName)->id, $level);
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
     * All hull machine names from the standing-fleet mix of the given
     * behavior profile that have a queued build on this planet.
     *
     * @return array<int, string>
     */
    private function queuedHulls(PlanetService $planet, string $profile): array
    {
        $machineNameByObject = [];
        foreach ((array) config('bots.military.fleet_mix.' . $profile) as $machineName => $weight) {
            $machineNameByObject[ObjectService::getObjectByMachineName($machineName)->id] = (string) $machineName;
        }

        $objectIds = UnitQueue::where('planet_id', $planet->getPlanetId())
            ->whereIn('object_id', array_keys($machineNameByObject))
            ->pluck('object_id')
            ->unique()
            ->all();

        return array_values(array_map(
            static fn (int $objectId): string => $machineNameByObject[$objectId],
            $objectIds,
        ));
    }

    /**
     * The standing fleet is a per-profile hull mix, not a wall of identical
     * light fighters: the General fleet fields heavy hulls (cruisers and
     * up, reapers included) once the tech tree unlocks them. The draw is
     * weighted, so light fighters may legitimately stay absent for a while
     * — the assertion is on the heavy lines, never on a specific hull.
     */
    public function testFleetMixGrowsBeyondLightFighters(): void
    {
        $bot = $this->createBot('general');
        $player = $this->reloadPlayer($bot);
        $home = $this->homePlanet($player);

        // Unlock every hull in the general mix (requirements read from
        // this fork's ship tables: the destroyer wants shipyard 9 and
        // hyperspace drive 6, the reaper weapon 8 and shielding 6).
        $this->setPlanetLevel($home, 'shipyard', 9);
        $player->setResearchLevel('combustion_drive', 3);
        $player->setResearchLevel('armor_technology', 3);
        $player->setResearchLevel('impulse_drive', 6);
        $player->setResearchLevel('ion_technology', 3);
        $player->setResearchLevel('hyperspace_drive', 6);
        $player->setResearchLevel('hyperspace_technology', 5);
        $player->setResearchLevel('laser_technology', 12);
        $player->setResearchLevel('plasma_technology', 5);
        $player->setResearchLevel('weapon_technology', 8);
        $player->setResearchLevel('shielding_technology', 6);
        $home->addResources(new Resources(200000000, 200000000, 200000000, 100000000));

        for ($visit = 0; $visit < 40; $visit++) {
            $this->playOnce($bot);
        }

        $home = $this->homePlanet($this->reloadPlayer($bot));
        $hulls = $this->queuedHulls($home, 'general');

        $this->assertNotEmpty(
            array_intersect(
                ['cruiser', 'battle_ship', 'battlecruiser', 'bomber', 'destroyer', 'reaper'],
                $hulls,
            ),
            'The General fleet must field heavy hulls once the tech tree unlocks them.',
        );
        $this->assertGreaterThan(
            1,
            count($hulls),
            'A player fleet is a mix of hulls; the standing fleet must grow beyond one hull line.',
        );
    }
}
