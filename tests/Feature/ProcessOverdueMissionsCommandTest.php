<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Date;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\FleetMission;
use OGame\Models\Resources;
use OGame\Services\ObjectService;
use Tests\FleetDispatchTestCase;

/**
 * Tests for the safety-net mission sweeper (spaceshelf:scheduler:process-overdue-missions).
 *
 * Fleet missions normally resolve lazily on the owner's next tick. The sweeper
 * must resolve missions that are overdue beyond its grace period even when the
 * owner never ticks, while leaving freshly arrived missions (inside the grace
 * period) and missions still inside their holding time untouched.
 */
class ProcessOverdueMissionsCommandTest extends FleetDispatchTestCase
{
    /**
     * @var int The mission type for the test.
     */
    protected int $missionType = 3;

    /**
     * @var string The mission name for the test, displayed in UI.
     */
    protected string $missionName = 'Transport';

    /**
     * Prepare the planet for the test so it can dispatch a small transport fleet.
     *
     * @return void
     */
    protected function basicSetup(): void
    {
        $this->planetSetObjectLevel('robot_factory', 2);
        $this->planetSetObjectLevel('shipyard', 1);
        $this->planetSetObjectLevel('research_lab', 1);
        $this->playerSetResearchLevel('energy_technology', 1);
        $this->playerSetResearchLevel('combustion_drive', 1);
        $this->planetAddUnit('small_cargo', 5);
        $this->planetAddResources(new Resources(5000, 5000, 100000, 0));
    }

    /**
     * Dispatch one small transport to a foreign clean planet, then backdate it so
     * it arrived a given number of seconds ago. The owner never ticks in these
     * tests, so only the sweeper can resolve the mission.
     *
     * @param int $arrivalAgeSeconds How long ago (in seconds) the mission arrived.
     * @return FleetMission The backdated outbound mission.
     */
    private function dispatchBackdatedTransport(int $arrivalAgeSeconds): FleetMission
    {
        $units = new UnitCollection();
        $units->addUnit(ObjectService::getUnitObjectByMachineName('small_cargo'), 1);
        $this->sendMissionToOtherPlayerCleanPlanet($units, new Resources(100, 100, 0, 0));

        /** @var FleetMission $mission */
        $mission = FleetMission::where('mission_type', 3)->where('processed', 0)->sole();

        $now = (int) Date::now()->timestamp;
        $mission->time_departure = $now - $arrivalAgeSeconds - 3600;
        $mission->time_arrival = $now - $arrivalAgeSeconds;
        $mission->save();

        return $mission;
    }

    /**
     * A mission overdue well beyond the grace period is resolved by the sweeper
     * even though the owner never ticks: cargo lands and the return leg spawns.
     *
     * @return void
     */
    public function testSweepResolvesMissionOverdueBeyondGracePeriod(): void
    {
        $this->basicSetup();

        // Arrived one hour ago: far beyond the 15-minute grace period.
        $mission = $this->dispatchBackdatedTransport(3600);
        $this->assertFalse((bool) $mission->processed);

        // @phpstan-ignore-next-line
        $this->artisan('spaceshelf:scheduler:process-overdue-missions')->assertExitCode(0);

        $this->assertTrue(
            (bool) $mission->refresh()->processed,
            'The sweeper must process missions overdue beyond the grace period.'
        );

        // The transport arrival unloads its cargo and spawns the return leg.
        $returnLeg = FleetMission::where('parent_id', $mission->id)->sole();
        $this->assertSame(0, (int) $returnLeg->processed);
    }

    /**
     * A mission that arrived inside the grace period belongs to the owner's own
     * lazy processing — the sweeper must not touch it.
     *
     * @return void
     */
    public function testSweepLeavesRecentlyArrivedMissionsToOwnerTick(): void
    {
        $this->basicSetup();

        // Arrived five minutes ago: inside the 15-minute grace period.
        $mission = $this->dispatchBackdatedTransport(300);

        // @phpstan-ignore-next-line
        $this->artisan('spaceshelf:scheduler:process-overdue-missions')->assertExitCode(0);

        $this->assertFalse(
            (bool) $mission->refresh()->processed,
            'Freshly arrived missions must be left to the owner tick.'
        );
    }

    /**
     * A mission whose physical arrival passed but whose holding time is still
     * running is not due yet: the sweeper must skip it (due = arrival + hold).
     *
     * @return void
     */
    public function testSweepSkipsMissionsStillInsideHoldingTime(): void
    {
        $this->basicSetup();

        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);

        $now = (int) Date::now()->timestamp;

        // Physical arrival one hour ago, but the hold runs two hours: the due
        // time (arrival + hold) is still in the future.
        $mission = FleetMission::forceCreate([
            'user_id' => $player->getId(),
            'planet_id_from' => $this->planetService->getPlanetId(),
            'mission_type' => 3,
            'time_departure' => $now - 10800,
            'time_arrival' => $now - 3600,
            'time_holding' => 7200,
            'processed' => 0,
        ]);

        // @phpstan-ignore-next-line
        $this->artisan('spaceshelf:scheduler:process-overdue-missions')->assertExitCode(0);

        $mission->refresh();
        $this->assertFalse((bool) $mission->processed);
        $this->assertSame(0, (int) $mission->update_failures);
    }
}
