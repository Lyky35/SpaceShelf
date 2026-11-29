<?php

namespace Tests\Feature\FleetDispatch;

use Illuminate\Testing\TestResponse;
use OGame\Factories\PlanetServiceFactory;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\AllianceMember;
use OGame\Models\Enums\PlanetType;
use OGame\Models\FleetMission;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Models\User;
use OGame\Services\AllianceService;
use OGame\Services\ObjectService;
use OGame\Services\PlanetService;
use OGame\Services\SettingsService;
use Tests\FleetDispatchTestCase;

/**
 * Tests for the fork-original same-alliance attack block: dispatch checks,
 * fleet dispatch and the missile-attack endpoint must all reject targets
 * owned by alliance mates (mirrors reported vanilla dispatch behavior).
 */
class FleetDispatchAllianceBlockTest extends FleetDispatchTestCase
{
    /**
     * @var int The mission type for the base-class helpers (Attack).
     */
    protected int $missionType = 1;

    /**
     * @var string The mission name for the test, displayed in UI.
     */
    protected string $missionName = 'Attack';

    /**
     * @var PlanetService|null The alliance member's planet for the current test.
     */
    protected ?PlanetService $allyPlanet = null;

    /**
     * @var int|null Alliance created during the current test (cleaned up in tearDown).
     */
    protected ?int $createdAllianceId = null;

    /**
     * @var array<int> Extra user IDs created by these tests, cleaned up in tearDown.
     */
    protected static array $createdUserIds = [];

    /**
     * Prepare the planet with units + research for attack, moon destruction
     * and missile scenarios.
     */
    protected function basicSetup(): void
    {
        $this->planetAddUnit('light_fighter', 20);
        $this->planetAddUnit('deathstar', 10);
        $this->planetAddUnit('interplanetary_missile', 10);

        $this->playerSetResearchLevel('computer_technology', 5);
        $this->playerSetResearchLevel('impulse_drive', 5);

        $settingsService = resolve(SettingsService::class);
        $settingsService->set('economy_speed', 1);
        $settingsService->set('fleet_speed_war', 1);
        $settingsService->set('fleet_speed_holding', 1);
        $settingsService->set('fleet_speed_peaceful', 1);
        $settingsService->set('attack_block_until', 0);

        $this->planetAddResources(new Resources(0, 0, 1_000_000, 0));
    }

    protected function messageCheckMissionArrival(): void
    {
        // Not used by this test class.
    }

    protected function messageCheckMissionReturn(): void
    {
        // Not used by this test class.
    }

    /**
     * Clean up alliance + extra user rows so state never leaks between tests.
     */
    protected function tearDown(): void
    {
        if ($this->createdAllianceId !== null) {
            AllianceMember::where('alliance_id', $this->createdAllianceId)->delete();
            \OGame\Models\Alliance::where('id', $this->createdAllianceId)->delete();
            $this->createdAllianceId = null;
        }

        while (!empty(self::$createdUserIds)) {
            $userId = array_shift(self::$createdUserIds);
            User::where('id', $userId)->update(['alliance_id' => null]);
        }

        User::where('id', $this->currentUserId)->update(['alliance_id' => null]);

        $this->allyPlanet = null;

        parent::tearDown();
    }

    /**
     * Put a fresh foreign player with a planet into the current player's alliance.
     */
    protected function createAllyPlayer(): PlanetService
    {
        $allianceService = resolve(AllianceService::class);
        $alliance = $allianceService->createAlliance($this->currentUserId, 'BLK' . rand(1000, 9999), 'Alliance Block Test');
        $this->createdAllianceId = $alliance->id;

        $allyUser = User::factory()->create();
        self::$createdUserIds[] = $allyUser->id;

        $allyPlanet = $this->createPlanetAtSafeCoordinate($allyUser->id);
        $this->allyPlanet = $allyPlanet;

        $allyUser->alliance_id = $alliance->id;
        $allyUser->alliance_left_at = null;
        $allyUser->save();

        AllianceMember::create([
            'alliance_id' => $alliance->id,
            'user_id' => $allyUser->id,
            'rank_id' => null,
            'joined_at' => now(),
        ]);

        return $allyPlanet;
    }

    /**
     * Build a unit collection from machine names.
     *
     * @param array<string, int> $units machine_name => amount
     */
    private function unitCollection(array $units): UnitCollection
    {
        $collection = new UnitCollection();
        foreach ($units as $machineName => $amount) {
            $collection->addUnit(ObjectService::getUnitObjectByMachineName($machineName), $amount);
        }

        return $collection;
    }

    /**
     * POST the fleet check-target endpoint with an explicit mission id.
     *
     * @param array<string, int> $units machine_name => amount
     */
    private function postCheckTarget(Coordinate $coordinates, array $units, PlanetType $planetType, int $mission): TestResponse
    {
        $unitsArray = [];
        foreach ($this->unitCollection($units)->units as $unit) {
            $unitsArray['am' . $unit->unitObject->id] = $unit->amount;
        }

        return $this->post('/ajax/fleet/dispatch/check-target', [
            'galaxy' => $coordinates->galaxy,
            'system' => $coordinates->system,
            'position' => $coordinates->position,
            'type' => $planetType->value,
            'mission' => $mission,
            '_token' => csrf_token(),
            ...$unitsArray,
        ]);
    }

    /**
     * Test that the attack order is disabled for an alliance mate's planet
     * and the buddy/ally hint flag is true.
     */
    public function testCheckTargetAttackDisabledForAllianceMate(): void
    {
        $this->basicSetup();
        $allyPlanet = $this->createAllyPlayer();

        $response = $this->postCheckTarget($allyPlanet->getPlanetCoordinates(), ['light_fighter' => 5], PlanetType::Planet, 1);
        $response->assertStatus(200);
        $response->assertJsonPath('orders.1', false);
        $response->assertJsonPath('targetIsBuddyOrAllyMember', true);
    }

    /**
     * Control: the attack order stays enabled for a non-allied foreign planet
     * and the buddy/ally hint flag is false.
     */
    public function testCheckTargetAttackEnabledForNonAlly(): void
    {
        $this->basicSetup();
        $foreignPlanet = $this->createForeignPlanet();

        $response = $this->postCheckTarget($foreignPlanet->getPlanetCoordinates(), ['light_fighter' => 5], PlanetType::Planet, 1);
        $response->assertStatus(200);
        $response->assertJsonPath('orders.1', true);
        $response->assertJsonPath('targetIsBuddyOrAllyMember', false);
    }

    /**
     * Test that sending an attack fleet to an alliance mate is rejected
     * and no mission row is created.
     */
    public function testSendFleetAttackRejectedForAllianceMate(): void
    {
        $this->basicSetup();
        $allyPlanet = $this->createAllyPlayer();

        $this->dispatchFleet(
            $allyPlanet->getPlanetCoordinates(),
            $this->unitCollection(['light_fighter' => 5]),
            new Resources(0, 0, 0, 0),
            PlanetType::Planet,
            0,
            false
        );

        $this->assertFalse(
            FleetMission::where('user_id', $this->currentUserId)->where('mission_type', 1)->exists(),
            'Attack mission row was created against an alliance mate.'
        );
    }

    /**
     * Test that the moon destruction order is disabled for an alliance mate's moon.
     */
    public function testCheckTargetMoonDestructionDisabledForAllianceMate(): void
    {
        $this->basicSetup();
        $allyPlanet = $this->createAllyPlayer();

        $planetServiceFactory = resolve(PlanetServiceFactory::class);
        $allyMoon = $planetServiceFactory->createMoonForPlanet($allyPlanet, 10000, 20);

        $response = $this->postCheckTarget($allyMoon->getPlanetCoordinates(), ['deathstar' => 5], PlanetType::Moon, 9);
        $response->assertStatus(200);
        $response->assertJsonPath('orders.9', false);
    }

    /**
     * Control: the moon destruction order stays enabled for a non-allied moon.
     */
    public function testCheckTargetMoonDestructionEnabledForNonAlly(): void
    {
        $this->basicSetup();
        $foreignPlanet = $this->createForeignPlanet();

        $planetServiceFactory = resolve(PlanetServiceFactory::class);
        $foreignMoon = $planetServiceFactory->createMoonForPlanet($foreignPlanet, 10000, 20);

        $response = $this->postCheckTarget($foreignMoon->getPlanetCoordinates(), ['deathstar' => 5], PlanetType::Moon, 9);
        $response->assertStatus(200);
        $response->assertJsonPath('orders.9', true);
    }

    /**
     * Test that the galaxy missile-attack endpoint rejects alliance mates.
     */
    public function testMissileAttackEndpointRejectsAllianceMate(): void
    {
        $this->basicSetup();
        $allyPlanet = $this->createAllyPlayer();
        $coords = $allyPlanet->getPlanetCoordinates();

        $response = $this->post('/ajax/galaxy/missile-attack', [
            'galaxy' => $coords->galaxy,
            'system' => $coords->system,
            'position' => $coords->position,
            'type' => PlanetType::Planet->value,
            'missile_count' => 1,
            'target_priority' => 0,
            '_token' => csrf_token(),
        ]);

        $response->assertStatus(403);
        $response->assertJson(['success' => false]);

        $this->assertFalse(
            FleetMission::where('user_id', $this->currentUserId)->where('mission_type', 10)->exists(),
            'Missile mission row was created against an alliance mate.'
        );
    }

    /**
     * Control: the missile-attack endpoint still works against a non-allied planet.
     */
    public function testMissileAttackEndpointWorksForNonAlly(): void
    {
        $this->basicSetup();
        $foreignPlanet = $this->createForeignPlanet();
        $coords = $foreignPlanet->getPlanetCoordinates();

        $response = $this->post('/ajax/galaxy/missile-attack', [
            'galaxy' => $coords->galaxy,
            'system' => $coords->system,
            'position' => $coords->position,
            'type' => PlanetType::Planet->value,
            'missile_count' => 1,
            'target_priority' => 0,
            '_token' => csrf_token(),
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }
}
