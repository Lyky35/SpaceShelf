<?php

namespace Tests\Unit\BattleEngine;

use OGame\GameMissions\BattleEngine\BattleEngine;
use OGame\GameMissions\BattleEngine\Models\AttackerFleet;
use OGame\GameMissions\BattleEngine\Models\BattleResult;
use OGame\GameMissions\BattleEngine\Models\DefenderFleet;
use OGame\GameMissions\BattleEngine\Models\DefenderFleetResult;
use OGame\GameMissions\BattleEngine\RustBattleEngine;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\Resources;
use OGame\Models\UserTech;
use OGame\Services\ObjectService;
use OGame\Services\PlayerService;
use ReflectionMethod;

class RustBattleEngineTest extends BattleEngineTestAbstract
{
    /**
     * Create a new BattleEngine instance. This allows the test class itself to change the BattleEngine
     * that is used for the actual tests defined in the abstract test class.
     *
     * @param UnitCollection $attackerFleet
     * @return BattleEngine
     */
    protected function createBattleEngine(UnitCollection $attackerFleet): BattleEngine
    {
        // Create defenders array with planet's stationary forces
        $defenders = [DefenderFleet::fromPlanet($this->planetService)];

        // Convert UnitCollection to AttackerFleet for the new multi-attacker architecture
        $attacker = new AttackerFleet();
        $attacker->units = $attackerFleet;
        $attacker->player = $this->playerService;
        $attacker->fleetMissionId = 0; // 0 for test battles without a real fleet mission
        $attacker->ownerId = $this->playerService->getId();
        $attacker->cargoResources = new Resources(0, 0, 0, 0);
        $attacker->isInitiator = true;
        $attacker->fleetMission = null;

        return new RustBattleEngine(
            [$attacker],
            $this->planetService,
            $defenders,
            $this->settingsService
        );
    }

    /**
     * Set up common test components.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Initialize the planet and user tech models with empty data to avoid errors.
        $this->createAndSetPlanetModel([]);
        $this->createAndSetUserTechModel([]);
    }

    /**
     * ACS defending fleets must compute their unit stats with their own owner's
     * technology, not the technology of the planet they are garrisoned on.
     */
    public function testDefenderFleetStatsUseFleetOwnerTechnology(): void
    {
        // The planet owner (stationary defense) has no shielding technology.
        $this->createAndSetUserTechModel([]);

        $lightFighter = ObjectService::getUnitObjectByMachineName('light_fighter');

        // Stationary defense fleet on the attacked planet.
        $planetUnits = new UnitCollection();
        $planetUnits->addUnit($lightFighter, 10);
        $planetFleet = new DefenderFleet();
        $planetFleet->units = $planetUnits;
        $planetFleet->player = $this->playerService;
        $planetFleet->ownerId = $this->playerService->getId();
        $planetFleet->fleetMissionId = 0;
        $planetFleet->fleetMission = null;

        // ACS defense fleet from an allied player with shielding technology 5.
        // A dummy player service (id 0) is used; the DTO ownerId below is what
        // the per-fleet lookup matches on.
        $acsPlayer = resolve(PlayerService::class);
        $acsPlayer->setUserTech(UserTech::factory()->make(['shielding_technology' => 5]));
        $acsUnits = new UnitCollection();
        $acsUnits->addUnit($lightFighter, 10);
        $acsFleet = new DefenderFleet();
        $acsFleet->units = $acsUnits;
        $acsFleet->player = $acsPlayer;
        $acsFleet->ownerId = 999;
        $acsFleet->fleetMissionId = 42;
        $acsFleet->fleetMission = null;

        // Minimal attacker so the battle engine constructor accepts the setup.
        $attacker = new AttackerFleet();
        $attacker->units = new UnitCollection();
        $attacker->player = $this->playerService;
        $attacker->fleetMissionId = 0;
        $attacker->ownerId = $this->playerService->getId();
        $attacker->cargoResources = new Resources(0, 0, 0, 0);
        $attacker->isInitiator = true;
        $attacker->fleetMission = null;

        $result = new BattleResult();
        $result->defenderFleetResults = [
            new DefenderFleetResult($planetFleet->fleetMissionId, $planetFleet->ownerId, $planetUnits),
            new DefenderFleetResult($acsFleet->fleetMissionId, $acsFleet->ownerId, $acsUnits),
        ];

        $engine = new RustBattleEngine([$attacker], $this->planetService, [$planetFleet, $acsFleet], $this->settingsService);

        $prepareInput = new ReflectionMethod($engine, 'prepareBattleInput');
        $input = $prepareInput->invoke($engine, $result);

        $planetShieldPoints = $input['defender_fleets'][0]->units->{$lightFighter->id}->shield_points;
        $acsShieldPoints = $input['defender_fleets'][1]->units->{$lightFighter->id}->shield_points;

        // The ACS fleet benefits from shielding technology 5 (+50%), the stationary
        // fleet of the planet owner does not.
        $this->assertGreaterThan($planetShieldPoints, $acsShieldPoints);
    }
}
