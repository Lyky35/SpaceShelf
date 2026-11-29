<?php

namespace Tests\Feature;

use OGame\Factories\PlanetServiceFactory;
use OGame\Models\AllianceMember;
use OGame\Models\User;
use OGame\Services\AllianceService;
use OGame\Services\PlanetService;
use Tests\IsolatedAccountTestCase;

/**
 * Tests for the fork-original same-alliance galaxy link gating: attack and
 * moon-destruction links are hidden for alliance mates, ACS Defend is offered
 * to them, and the moon-destruction link uses mission id 9 (mirrors reported
 * vanilla behavior).
 */
class GalaxyAllianceMissionLinksTest extends IsolatedAccountTestCase
{
    /**
     * @var int|null Alliance created during the current test (cleaned up in tearDown).
     */
    private ?int $createdAllianceId = null;

    /**
     * @var array<int> Extra user IDs created by these tests (cleaned up in tearDown).
     */
    private static array $createdUserIds = [];

    /**
     * Remove alliance + user state created by these tests.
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

        parent::tearDown();
    }

    /**
     * Join the given foreign user into a fresh alliance with the current user.
     */
    private function makeAllianceMates(int $otherUserId): void
    {
        $allianceService = resolve(AllianceService::class);
        $alliance = $allianceService->createAlliance($this->currentUserId, 'LNK' . rand(1000, 9999), 'Galaxy Links Alliance');
        $this->createdAllianceId = $alliance->id;

        AllianceMember::create(['alliance_id' => $alliance->id, 'user_id' => $otherUserId]);
        $user = User::find($otherUserId);
        $this->assertNotNull($user);
        $user->alliance_id = $alliance->id;
        $user->save();
    }

    /**
     * Fetch the galaxy ajax row for the given planet's coordinates.
     *
     * @return array<string, mixed>
     */
    private function galaxyRow(PlanetService $planet): array
    {
        $this->get('/');
        $coordinates = $planet->getPlanetCoordinates();

        $response = $this->post('ajax/galaxy', [
            '_token' => csrf_token(),
            'galaxy' => $coordinates->galaxy,
            'system' => $coordinates->system,
        ]);

        $response->assertOk();

        foreach ($response->json('system.galaxyContent') as $row) {
            if (($row['position'] ?? null) === $coordinates->position) {
                return $row;
            }
        }

        $this->fail('No galaxy row found for coordinate ' . $coordinates->asString());
    }

    /**
     * Mission types available on the planet/moon entry with the given planetType in a row.
     *
     * @param array<string, mixed> $row
     * @return array<int, array<string, mixed>>
     */
    private function missionsForType(array $row, int $planetType): array
    {
        foreach ($row['planets'] ?? [] as $entry) {
            if (($entry['planetType'] ?? null) === $planetType) {
                return $entry['availableMissions'] ?? [];
            }
        }

        $this->fail("No planet entry with planetType {$planetType} found in galaxy row.");
    }

    /**
     * @param array<int, array<string, mixed>> $missions
     */
    private function hasMission(array $missions, int $missionType): bool
    {
        foreach ($missions as $mission) {
            if (($mission['missionType'] ?? null) === $missionType) {
                return true;
            }
        }

        return false;
    }

    /**
     * Test that an alliance mate's planet hides the attack link but still
     * offers transport, espionage and ACS Defend.
     */
    public function testGalaxyRowHidesAttackForAllianceMate(): void
    {
        $planet = $this->createForeignPlanet();
        $ownerId = $planet->getPlayer()?->getId();
        $this->assertNotNull($ownerId);
        $this->makeAllianceMates($ownerId);

        $missions = $this->missionsForType($this->galaxyRow($planet), 1);

        $this->assertFalse($this->hasMission($missions, 1), 'Attack link shown for alliance mate.');
        $this->assertTrue($this->hasMission($missions, 3), 'Transport link missing.');
        $this->assertTrue($this->hasMission($missions, 6), 'Espionage link missing.');
        $this->assertTrue($this->hasMission($missions, 5), 'ACS Defend link missing for alliance mate.');
    }

    /**
     * Control: a non-allied foreign planet keeps the attack link and has no
     * ACS Defend link (non-buddy).
     */
    public function testGalaxyRowShowsAttackForNonAlly(): void
    {
        $planet = $this->createForeignPlanet();

        $missions = $this->missionsForType($this->galaxyRow($planet), 1);

        $this->assertTrue($this->hasMission($missions, 1), 'Attack link missing for non-ally.');
        $this->assertFalse($this->hasMission($missions, 5), 'ACS Defend link shown for non-buddy.');
    }

    /**
     * Test that an alliance mate's moon hides the moon destruction link.
     */
    public function testGalaxyMoonHidesMoonDestructionForAllianceMate(): void
    {
        $planet = $this->createForeignPlanet();
        $ownerId = $planet->getPlayer()?->getId();
        $this->assertNotNull($ownerId);
        $this->makeAllianceMates($ownerId);

        $planetServiceFactory = resolve(PlanetServiceFactory::class);
        $planetServiceFactory->createMoonForPlanet($planet, 10000, 20);

        $missions = $this->missionsForType($this->galaxyRow($planet), 3);

        $this->assertFalse($this->hasMission($missions, 9), 'Moon destruction link shown for alliance mate.');
        $this->assertFalse($this->hasMission($missions, 1), 'Attack link shown on alliance mate moon.');
    }

    /**
     * Control: a non-allied foreign moon exposes the moon destruction link
     * with mission id 9 (mission 10 is the missile id, not dispatchable here).
     */
    public function testGalaxyMoonShowsMoonDestructionWithMissionId9ForNonAlly(): void
    {
        $planet = $this->createForeignPlanet();

        $planetServiceFactory = resolve(PlanetServiceFactory::class);
        $planetServiceFactory->createMoonForPlanet($planet, 10000, 20);

        $missions = $this->missionsForType($this->galaxyRow($planet), 3);

        foreach ($missions as $mission) {
            if (($mission['missionType'] ?? null) === 9) {
                $this->assertStringContainsString('mission=9', $mission['link']);
                $this->assertStringNotContainsString('mission=10', $mission['link']);

                return;
            }
        }

        $this->fail('Moon destruction link missing for non-ally moon.');
    }
}
