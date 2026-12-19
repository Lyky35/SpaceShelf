<?php

namespace Tests\Feature;

use OGame\Models\Resources;
use OGame\Models\UnitQueue;
use OGame\Services\ObjectService;
use OGame\Services\UnitQueueService;
use Tests\IsolatedAccountTestCase;

/**
 * Shield domes are a once-per-planet build: the max-build cap counts a
 * queued dome alongside a delivered one, so two domes of one type can
 * never be ordered back-to-back and both delivered. The delivered-only
 * cap let live bots end up with two small domes each; this pins the cap
 * the way the missile silo capacity already counts queued missiles.
 */
class ShieldDomeBuildCapTest extends IsolatedAccountTestCase
{
    private function basicSetup(int $shipyard = 1, int $shielding = 2): void
    {
        $this->planetSetObjectLevel('robot_factory', 1);
        $this->planetSetObjectLevel('shipyard', $shipyard);
        $this->playerSetResearchLevel('shielding_technology', $shielding);

        // Give plenty of resources so affordability never explains a result.
        $this->planetAddResources(new Resources(1000000, 1000000, 1000000, 0));
    }

    public function testDomeBuildableWhenNoneOwnedOrQueued(): void
    {
        $this->basicSetup();

        $this->assertEquals(
            1,
            ObjectService::getObjectMaxBuildAmount('small_shield_dome', $this->planetService, true),
        );
    }

    public function testQueuedDomeBlocksASecondOfTheSameType(): void
    {
        $this->basicSetup();

        $unitQueueService = resolve(UnitQueueService::class);
        $domeId = ObjectService::getObjectByMachineName('small_shield_dome')->id;

        // The first dome is in the shipyard but not delivered yet.
        $unitQueueService->add($this->planetService, $domeId, 1);

        $this->assertEquals(
            0,
            ObjectService::getObjectMaxBuildAmount('small_shield_dome', $this->planetService, true),
            'A queued dome counts toward the once-per-planet cap.',
        );

        // Ordering a second one changes nothing: the order is refused.
        $unitQueueService->add($this->planetService, $domeId, 1);

        $this->assertSame(
            1,
            (int) UnitQueue::where('planet_id', $this->planetService->getPlanetId())
                ->where('object_id', $domeId)
                ->sum('object_amount'),
            'The queue holds exactly one small dome — the second order was refused.',
        );
    }

    public function testDeliveredDomeBlocksRebuild(): void
    {
        $this->basicSetup();
        $this->planetAddUnit('small_shield_dome', 1);

        $this->assertEquals(
            0,
            ObjectService::getObjectMaxBuildAmount('small_shield_dome', $this->planetService, true),
        );
    }

    public function testDomeTypesAreCappedIndependently(): void
    {
        // Shipyard 6 + shielding 6 unlocks the large dome; a delivered
        // small dome does not block it — once per planet, per type.
        $this->basicSetup(shipyard: 6, shielding: 6);
        $this->planetAddUnit('small_shield_dome', 1);

        $this->assertEquals(
            1,
            ObjectService::getObjectMaxBuildAmount('large_shield_dome', $this->planetService, true),
        );
    }
}
