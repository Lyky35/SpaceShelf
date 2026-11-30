<?php

namespace Tests\Feature\Bots;

use OGame\Factories\PlayerServiceFactory;
use OGame\Services\ColonisationTargetFinder;
use OGame\Services\SettingsService;
use Tests\IsolatedAccountTestCase;

/**
 * Cross-galaxy colonisation dice (bots.colonisation.cross_galaxy_chance):
 * the target finder stays in the home galaxy by default and switches to a
 * different one when the expedition dice is forced on.
 */
class BotColonisationGalaxyTest extends IsolatedAccountTestCase
{
    /**
     * Probe findFor() repeatedly; universe emptiness makes single probes
     * flaky, so collect every hit within the given number of searches.
     *
     * @return array<int, int> galaxy numbers of found coordinates
     */
    private function foundGalaxies(int $searches): array
    {
        $finder = resolve(ColonisationTargetFinder::class);
        $player = resolve(PlayerServiceFactory::class)->make($this->currentUserId);
        $galaxies = [];

        for ($i = 0; $i < $searches; $i++) {
            $coordinate = $finder->findFor($player, 12);
            if ($coordinate !== null) {
                $galaxies[] = $coordinate->galaxy;
            }
        }

        return $galaxies;
    }

    public function testHomeGalaxyOnlyByDefault(): void
    {
        config(['bots.colonisation.cross_galaxy_chance' => 0.0]);

        $homeGalaxy = $this->planetService->getPlanetCoordinates()->galaxy;
        $galaxies = $this->foundGalaxies(10);

        $this->assertNotEmpty($galaxies, 'Finder should locate free coordinates in a sparse test universe.');
        foreach ($galaxies as $galaxy) {
            $this->assertSame($homeGalaxy, $galaxy, 'Zero chance must keep every target in the home galaxy.');
        }
    }

    public function testForcedExpeditionPicksAnotherValidGalaxy(): void
    {
        resolve(SettingsService::class)->set('number_of_galaxies', 3);
        config(['bots.colonisation.cross_galaxy_chance' => 1.0]);

        $homeGalaxy = $this->planetService->getPlanetCoordinates()->galaxy;
        $galaxies = $this->foundGalaxies(10);

        $this->assertNotEmpty($galaxies);
        foreach ($galaxies as $galaxy) {
            $this->assertNotSame($homeGalaxy, $galaxy, 'Forced expedition must leave the home galaxy.');
            $this->assertGreaterThanOrEqual(1, $galaxy);
            $this->assertLessThanOrEqual(3, $galaxy, 'Expedition galaxy must respect the universe size.');
        }
    }

    public function testSingleGalaxyUniverseNeverLeavesHome(): void
    {
        resolve(SettingsService::class)->set('number_of_galaxies', 1);
        config(['bots.colonisation.cross_galaxy_chance' => 1.0]);

        $homeGalaxy = $this->planetService->getPlanetCoordinates()->galaxy;
        $galaxies = $this->foundGalaxies(5);

        foreach ($galaxies as $galaxy) {
            $this->assertSame($homeGalaxy, $galaxy);
        }
    }
}
