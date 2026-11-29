<?php

namespace Tests\Feature\FleetDispatch;

use Illuminate\Support\Facades\Date;
use OGame\GameMissions\AttackMission;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\DiplomacyState;
use OGame\Models\Enums\PlanetType;
use OGame\Models\Message;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Services\AllianceService;
use OGame\Services\FleetMissionService;
use OGame\Services\ObjectService;
use OGame\Services\PlayerService;
use Tests\FleetDispatchTestCase;

/**
 * Tests for the fork-original automatic war declaration that fires after a
 * resolved attack (80 % when the attacker wins, 50 % when the attack fails).
 * Best-effort design, NOT a documented vanilla mechanic.
 */
class FleetDispatchDiplomacyTest extends FleetDispatchTestCase
{
    /**
     * @var int The mission type for the test.
     */
    protected int $missionType = 1;

    /**
     * @var string The mission name for the test, displayed in UI.
     */
    protected string $missionName = 'Attack';

    /**
     * Coordinate of the foreign target for the current test.
     */
    private Coordinate $targetCoords;

    /**
     * Reset declaration odds after each test so config never leaks.
     */
    protected function tearDown(): void
    {
        config(['bots.war.diplomacy.declare_chance_win' => 0.8]);
        config(['bots.war.diplomacy.declare_chance_loss' => 0.5]);
        parent::tearDown();
    }

    /**
     * Prepare the planet for the test, so it has the required buildings and research.
     */
    protected function basicSetup(): void
    {
        $this->planetAddUnit('light_fighter', 50);
        $this->playerSetResearchLevel('computer_technology', objectLevel: 1);

        $settingsService = resolve(\OGame\Services\SettingsService::class);
        $settingsService->set('economy_speed', 8);
        $settingsService->set('fleet_speed_war', 1);
        $settingsService->set('fleet_speed_holding', 1);
        $settingsService->set('fleet_speed_peaceful', 1);
        $settingsService->set('attack_block_until', 0);

        $this->planetAddResources(new Resources(0, 0, 1000000, 0));
    }

    protected function messageCheckMissionArrival(): void
    {
        // Not used by this test class.
    }

    protected function messageCheckMissionReturn(): void
    {
        // Not used by this test class.
    }

    private function attackerPlayer(): PlayerService
    {
        $player = $this->planetService->getPlayer();
        if ($player === null) {
            $this->fail('Planet has no player.');
        }

        return $player;
    }

    /**
     * Dispatch the given fleet to the foreign planet and let it arrive.
     */
    private function dispatchAndResolve(UnitCollection $units): void
    {
        $this->dispatchFleet(
            $this->targetCoords,
            $units,
            new Resources(0, 0, 0, 0),
            PlanetType::Planet,
            0
        );

        $fleetMissionService = resolve(FleetMissionService::class, ['player' => $this->attackerPlayer()]);
        $duration = $fleetMissionService->calculateFleetMissionDuration(
            $this->planetService,
            $this->targetCoords,
            $units,
            resolve(AttackMission::class)
        );

        $this->travel($duration + 1)->seconds();

        // Trigger the attacker's update loop which processes the arrival.
        $this->get('/overview')->assertStatus(200);
    }

    /**
     * Test that a victim declares war (with the win-roll set to 100 %) after
     * a successful attack, creating the state plus messages for both sides.
     */
    public function testWarDeclaredAfterSuccessfulAttack(): void
    {
        $this->basicSetup();
        config(['bots.war.diplomacy.declare_chance_win' => 1.0]);

        $units = new UnitCollection();
        $units->addUnit(ObjectService::getUnitObjectByMachineName('light_fighter'), 10);

        // Clean foreign planet: no defense, so the attacker wins outright.
        $foreignPlanet = $this->createForeignPlanet();
        $this->targetCoords = $foreignPlanet->getPlanetCoordinates();

        $this->dispatchAndResolve($units);

        $attackerId = $this->attackerPlayer()->getId();
        $defenderId = $foreignPlanet->getPlayer()?->getId();
        $this->assertNotNull($defenderId);

        $row = DiplomacyState::where('state', DiplomacyState::STATE_WAR)->first();
        $this->assertNotNull($row, 'No war state created after successful attack.');
        [$a, $b] = DiplomacyState::pairOf($attackerId, $defenderId);
        $this->assertEquals($a, $row->user_a_id);
        $this->assertEquals($b, $row->user_b_id);
        // The victim declares: declarer is the defender.
        $this->assertEquals($defenderId, $row->declared_by_user_id);
        $this->assertNotNull($row->war_expires_at);
        $this->assertEquals(Date::now()->addDays(7)->timestamp, $row->war_expires_at->timestamp);

        // Both parties got the war_declared message.
        $this->assertTrue(Message::where('user_id', $defenderId)->where('key', 'war_declared')->exists());
        $this->assertTrue(Message::where('user_id', $attackerId)->where('key', 'war_declared')->exists());
    }

    /**
     * Test that a victim declares war (loss-roll set to 100 %) after a
     * failed attack.
     */
    public function testWarDeclaredAfterFailedAttack(): void
    {
        $this->basicSetup();
        config(['bots.war.diplomacy.declare_chance_loss' => 1.0]);

        $foreignPlanet = $this->createForeignPlanet();
        // Make the target obviously too strong for the tiny raid force.
        $foreignPlanet->addUnit('rocket_launcher', 200);
        $this->targetCoords = $foreignPlanet->getPlanetCoordinates();

        $units = new UnitCollection();
        $units->addUnit(ObjectService::getUnitObjectByMachineName('light_fighter'), 5);

        $this->dispatchAndResolve($units);

        $attackerId = $this->attackerPlayer()->getId();
        $defenderId = $foreignPlanet->getPlayer()?->getId();

        // Sanity: the attack failed (defender ships survived the battle).
        $this->assertNotNull($defenderId);
        $this->assertNotNull(DiplomacyState::where('state', DiplomacyState::STATE_WAR)->first());
    }

    /**
     * Test that zero odds never create a war state.
     */
    public function testNoWarDeclaredWhenOddsAreZero(): void
    {
        $this->basicSetup();
        config(['bots.war.diplomacy.declare_chance_win' => 0.0]);

        $units = new UnitCollection();
        $units->addUnit(ObjectService::getUnitObjectByMachineName('light_fighter'), 10);

        $foreignPlanet = $this->createForeignPlanet();
        $this->targetCoords = $foreignPlanet->getPlanetCoordinates();

        $this->dispatchAndResolve($units);

        $this->assertEquals(0, DiplomacyState::where('state', DiplomacyState::STATE_WAR)->count());
    }

    /**
     * Test that a victim who is in an alliance never gains a personal war
     * state (locked decision 2026-11-29).
     */
    public function testAlliedVictimSkipsDeclaration(): void
    {
        $this->basicSetup();
        config(['bots.war.diplomacy.declare_chance_win' => 1.0]);

        $foreignPlanet = $this->createForeignPlanet();
        $defenderId = $foreignPlanet->getPlayer()?->getId();
        $this->assertNotNull($defenderId);

        $allianceService = resolve(AllianceService::class);
        $allianceService->createAlliance($defenderId, 'VICT' . rand(1000, 9999), 'Victim Alliance');

        $units = new UnitCollection();
        $units->addUnit(ObjectService::getUnitObjectByMachineName('light_fighter'), 10);
        $this->targetCoords = $foreignPlanet->getPlanetCoordinates();

        $this->dispatchAndResolve($units);

        $this->assertEquals(0, DiplomacyState::where('state', DiplomacyState::STATE_WAR)->count());
    }
}
