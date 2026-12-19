<?php

namespace Tests\Feature;

use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Services\NPCFleetGeneratorService;
use OGame\Services\ObjectService;
use Tests\IsolatedAccountTestCase;

/**
 * Fork-original NPC encounter sizing (best-effort, NOT documented upstream):
 * the enemy fleet is a random collection relative to the fleet sent on the
 * expedition — 80% about the same size, 10% smaller, 10% larger. The vanilla
 * enemy tech distinction is kept (pirates player tech - 3, aliens + 3).
 */
class ExpeditionNPCEncounterSizingTest extends IsolatedAccountTestCase
{
    /**
     * Total ship value of a UnitCollection (mirrors the generator's own math).
     */
    private function fleetValue(UnitCollection $fleet): int
    {
        $total = 0;
        foreach ($fleet->units as $unit) {
            $total += $unit->unitObject->price->resources->sum() * $unit->amount;
        }

        return (int)$total;
    }

    public function testFleetSizingBands(): void
    {
        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);

        // A big, uniform player fleet keeps the cargo-filler remainder
        // negligible so rolled value bands classify unambiguously.
        $playerFleet = new UnitCollection();
        $playerFleet->addUnit(ObjectService::getUnitObjectByMachineName('large_cargo'), 500);
        $playerValue = $this->fleetValue($playerFleet);

        $generator = resolve(NPCFleetGeneratorService::class);
        $counts = ['smaller' => 0, 'same' => 0, 'larger' => 0];
        $runs = 300;

        foreach (['pirate', 'alien'] as $npcType) {
            for ($i = 0; $i < $runs; $i++) {
                $data = $generator->generateEnemyFleet($playerFleet, $player, $npcType);

                // The encounter is always a real fight: never an empty fleet.
                $this->assertGreaterThan(0, $data['fleet']->getAmount(), 'NPC fleet must never be empty');

                // Classify by value: bands are 50-80% (smaller), 90-110%
                // (same), 125-200% (larger) of the sent fleet value; the
                // thresholds sit in the gaps with slack for the fill remainder.
                $ratio = $this->fleetValue($data['fleet']) / $playerValue;
                if ($ratio < 0.85) {
                    $counts['smaller']++;
                } elseif ($ratio <= 1.17) {
                    $counts['same']++;
                } else {
                    $counts['larger']++;
                }
            }
        }

        $totalRuns = $runs * 2;

        echo "\nSize band distribution: smaller={$counts['smaller']}, same={$counts['same']}, larger={$counts['larger']} (of {$totalRuns})\n";

        // 80% same: Binomial(600, 0.8), mean 480, sd ~9.8 — allow a wide margin.
        $this->assertGreaterThanOrEqual(360, $counts['same']);
        // 10% smaller and 10% larger: Binomial(600, 0.1), mean 60, sd ~7.3.
        $this->assertGreaterThanOrEqual(20, $counts['smaller']);
        $this->assertLessThanOrEqual(130, $counts['smaller']);
        $this->assertGreaterThanOrEqual(20, $counts['larger']);
        $this->assertLessThanOrEqual(130, $counts['larger']);
    }

    public function testNpcTechLevelsKeepTheVanillaDistinction(): void
    {
        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);

        foreach (['weapon_technology', 'shielding_technology', 'armor_technology'] as $tech) {
            $this->playerSetResearchLevel($tech, 10);
        }

        $playerFleet = new UnitCollection();
        $playerFleet->addUnit(ObjectService::getUnitObjectByMachineName('cruiser'), 10);

        $generator = resolve(NPCFleetGeneratorService::class);

        // Pirates: player tech - 3.
        $pirateData = $generator->generateEnemyFleet($playerFleet, $player, 'pirate');
        foreach (['weapon_technology', 'shielding_technology', 'armor_technology'] as $tech) {
            $this->assertSame(7, $pirateData['player']->getResearchLevel($tech), "Pirate {$tech} should be player tech - 3");
        }

        // Aliens: player tech + 3.
        $alienData = $generator->generateEnemyFleet($playerFleet, $player, 'alien');
        foreach (['weapon_technology', 'shielding_technology', 'armor_technology'] as $tech) {
            $this->assertSame(13, $alienData['player']->getResearchLevel($tech), "Alien {$tech} should be player tech + 3");
        }
    }

    public function testPirateTechNeverGoesBelowZero(): void
    {
        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);

        // Fresh test users have tech level 0; pirates clamp at 0.
        $playerFleet = new UnitCollection();
        $playerFleet->addUnit(ObjectService::getUnitObjectByMachineName('cruiser'), 10);

        $generator = resolve(NPCFleetGeneratorService::class);
        $pirateData = $generator->generateEnemyFleet($playerFleet, $player, 'pirate');

        foreach (['weapon_technology', 'shielding_technology', 'armor_technology'] as $tech) {
            $this->assertSame(0, $pirateData['player']->getResearchLevel($tech), "Pirate {$tech} should clamp at 0");
        }
    }
}
