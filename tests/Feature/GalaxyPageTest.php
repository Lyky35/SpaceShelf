<?php

namespace Tests\Feature;

use Tests\IsolatedAccountTestCase;

class GalaxyPageTest extends IsolatedAccountTestCase
{
    public function testGalaxyPageRendersAllianceSystemConfiguration(): void
    {
        $this->get('/galaxy')->assertOk()->assertSeeHtml('window.allianceSystemConfig')->assertSeeHtml('planetId: ' . $this->currentPlanetId);
    }

    public function testGalaxyConfigurationUsesSelectedPlanet(): void
    {
        $this->assertNotNull($this->secondPlanetService);
        $planetId = $this->secondPlanetService->getPlanetId();

        $this->get('/galaxy?cp=' . $planetId)->assertOk()->assertSeeHtml('planetId: ' . $planetId);
    }
}
