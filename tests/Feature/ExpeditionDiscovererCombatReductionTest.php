<?php

namespace Tests\Feature;

use Exception;
use OGame\Enums\CharacterClass;
use OGame\GameMissions\ExpeditionMission;
use OGame\GameMissions\Models\ExpeditionOutcomeType;
use OGame\Models\FleetMission;
use OGame\Models\Resources;
use OGame\Services\SettingsService;
use ReflectionClass;
use Tests\FleetDispatchTestCase;

/**
 * Test the expedition combat-encounter gate across character classes.
 *
 * The Discoverer enemy-chance halving was removed: every class now rolls
 * the full configured encounter gate (expedition_combat_encounter_chance),
 * and the pirates/aliens weights only split an encounter between the two
 * enemy types. These tests pin that Discoverer and Collector now see the
 * same combat rate.
 */
class ExpeditionDiscovererCombatReductionTest extends FleetDispatchTestCase
{
    protected int $missionType = 15; // Expedition
    protected string $missionName = 'Expedition';

    /**
     * Prepare the planet for the test.
     *
     * @return void
     */
    protected function basicSetup(): void
    {
        $this->planetAddUnit('large_cargo', 5000);
        $this->planetAddUnit('espionage_probe', 1);

        // Set astrophysics research level to 1 to allow expeditions.
        $this->playerSetResearchLevel('astrophysics', 1);
        // Set computer technology to a high enough level to allow enough concurrent fleets.
        $this->playerSetResearchLevel('computer_technology', 10);

        // Set the fleet and economy speed to 1x for this test.
        $settingsService = resolve(SettingsService::class);
        $settingsService->set('economy_speed', 1);
        $settingsService->set('fleet_speed_war', 1);
        $settingsService->set('fleet_speed_holding', 1);
        $settingsService->set('fleet_speed_peaceful', 1);
        $this->planetAddResources(new Resources(0, 0, 100000, 0));
    }

    protected function messageCheckMissionArrival(): void
    {
        // Not needed for this test
    }

    protected function messageCheckMissionReturn(): void
    {
        // Not needed for this test
    }

    /**
     * Clean up after each test to avoid polluting other tests.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $player = $this->planetService->getPlayer();
        if ($player === null) {
            $this->fail('Player not found.');
        }

        // Delete any test missions we created
        FleetMission::where('user_id', $player->getUser()->id)->delete();

        // Reset character class
        $user = $player->getUser();
        $user->character_class = null;
        $user->save();

        parent::tearDown();
    }

    /**
     * Test that Discoverer and Collector now see the same combat encounter rate.
     * Uses statistical sampling by calling selectRandomOutcome directly.
     *
     * With the encounter gate, the combat chance is a flat configured
     * percentage (expedition_combat_encounter_chance, tested here at 40%),
     * not derived from the outcome weights. The Discoverer halving was
     * removed, so both classes roll the full gate. The pirates/aliens
     * weights only split an encounter between the two enemy types.
     *
     * @throws Exception
     */
    public function testDiscovererAndCollectorSeeEqualCombatRates(): void
    {
        $this->basicSetup();

        // Configure the encounter gate at a test-friendly rate and pin the
        // enemy split weights (30:20 = 60% pirates, 40% aliens of encounters).
        $settingsService = resolve(SettingsService::class);
        $settingsService->set('expedition_combat_encounter_chance', 40);
        $settingsService->set('expedition_weight_pirates', 30);
        $settingsService->set('expedition_weight_aliens', 20);
        $settingsService->set('expedition_weight_resources', 10);
        $settingsService->set('expedition_weight_ships', 10);
        $settingsService->set('expedition_weight_dark_matter', 10);
        $settingsService->set('expedition_weight_nothing', 10);
        $settingsService->set('expedition_weight_delay', 5);
        $settingsService->set('expedition_weight_speedup', 5);
        $settingsService->set('expedition_weight_black_hole', 0);
        $settingsService->set('expedition_weight_merchant', 0);
        $settingsService->set('expedition_weight_items', 0);

        // Create a test mission for Discoverer
        $player = $this->planetService->getPlayer();
        if ($player === null) {
            $this->fail('Player not found.');
        }
        $user = $player->getUser();
        $user->character_class = CharacterClass::DISCOVERER->value;
        $user->save();

        $discovererMission = new FleetMission();
        $discovererMission->user_id = $user->id;
        $discovererMission->mission_type = 15;
        $discovererMission->save();

        // Run outcome selection many times and count combat encounters
        $totalIterations = 1000;
        $discovererCombatCount = 0;

        $expeditionMission = resolve(ExpeditionMission::class);
        $reflection = new ReflectionClass($expeditionMission);
        $method = $reflection->getMethod('selectRandomOutcome');
        $method->setAccessible(true);

        for ($i = 0; $i < $totalIterations; $i++) {
            $outcome = $method->invoke($expeditionMission, $discovererMission);
            if ($outcome === ExpeditionOutcomeType::BattlePirates || $outcome === ExpeditionOutcomeType::BattleAliens) {
                $discovererCombatCount++;
            }
        }

        // Calculate Discoverer combat rate
        $discovererCombatRate = $discovererCombatCount / $totalIterations;

        // Now test with Collector class
        $user->character_class = CharacterClass::COLLECTOR->value;
        $user->save();

        $collectorMission = new FleetMission();
        $collectorMission->user_id = $user->id;
        $collectorMission->mission_type = 15;
        $collectorMission->save();

        $collectorCombatCount = 0;
        $collectorPirateCount = 0;

        for ($i = 0; $i < $totalIterations; $i++) {
            $outcome = $method->invoke($expeditionMission, $collectorMission);
            if ($outcome === ExpeditionOutcomeType::BattlePirates) {
                $collectorPirateCount++;
                $collectorCombatCount++;
            } elseif ($outcome === ExpeditionOutcomeType::BattleAliens) {
                $collectorCombatCount++;
            }
        }

        // Calculate Collector combat rate
        $collectorCombatRate = $collectorCombatCount / $totalIterations;

        // Expected rates with the gate at 40% (Discoverer halving removed):
        // Collector: combat = 40%
        // Discoverer: combat = 40% (full gate, no multiplier)
        // Ratio: 1.0
        // With 1000 samples, allow a generous margin for statistical variance.
        $expectedRatio = 1.0;
        $marginOfError = 0.20;

        $actualRatio = $collectorCombatRate > 0 ? $discovererCombatRate / $collectorCombatRate : 0;

        // Output debug info
        echo "\n";
        echo "Discoverer combat encounters: {$discovererCombatCount}/{$totalIterations} (" . round($discovererCombatRate * 100, 1) . "%)\n";
        echo "Collector combat encounters: {$collectorCombatCount}/{$totalIterations} (" . round($collectorCombatRate * 100, 1) . "%)\n";
        echo "Combat rate ratio (Discoverer/Collector): " . round($actualRatio, 3) . " (expected: ~{$expectedRatio})\n";
        echo "Note: the Discoverer halving was removed; both classes roll the full gate\n";

        // Assert that the Discoverer and Collector combat rates are approximately
        // equal (ratio ~1.0, with margin of error for statistical variance).
        $this->assertGreaterThanOrEqual(
            $expectedRatio - $marginOfError,
            $actualRatio,
            "Combat rate ratio should be at least " . ($expectedRatio - $marginOfError)
        );
        $this->assertLessThanOrEqual(
            $expectedRatio + $marginOfError,
            $actualRatio,
            "Combat rate ratio should be at most " . ($expectedRatio + $marginOfError)
        );

        // The weights split encounters between the enemy types: with
        // pirates=30 and aliens=20, expect ~60% of Collector's encounters to
        // be pirates. 400 expected encounters, sd ~15: allow +/- 100.
        $expectedPirateShare = 0.6;
        $this->assertGreaterThanOrEqual(
            $expectedPirateShare * $collectorCombatCount - 100,
            $collectorPirateCount,
            'Pirates should make up roughly 60% of combat encounters'
        );
        $this->assertLessThanOrEqual(
            $expectedPirateShare * $collectorCombatCount + 100,
            $collectorPirateCount,
            'Pirates should make up roughly 60% of combat encounters'
        );
    }

    /**
     * Test that the combat encounter reduction only affects combat outcomes.
     * Other outcomes should still occur at their normal rates.
     *
     * @throws Exception
     */
    public function testCombatReductionOnlyAffectsCombatOutcomes(): void
    {
        $this->basicSetup();

        // Set player as Discoverer
        $player = $this->planetService->getPlayer();
        if ($player === null) {
            $this->fail('Player not found.');
        }
        $user = $player->getUser();
        $user->character_class = CharacterClass::DISCOVERER->value;
        $user->save();

        // Configure expedition outcome weights with equal distribution
        $settingsService = resolve(SettingsService::class);
        $settingsService->set('expedition_combat_encounter_chance', 20);
        $settingsService->set('expedition_weight_pirates', 10);
        $settingsService->set('expedition_weight_aliens', 10);
        $settingsService->set('expedition_weight_resources', 10);
        $settingsService->set('expedition_weight_ships', 10);
        $settingsService->set('expedition_weight_nothing', 10);
        $settingsService->set('expedition_weight_dark_matter', 0);
        $settingsService->set('expedition_weight_delay', 0);
        $settingsService->set('expedition_weight_speedup', 0);
        $settingsService->set('expedition_weight_black_hole', 0);
        $settingsService->set('expedition_weight_merchant', 0);
        $settingsService->set('expedition_weight_items', 0);

        // Create a test mission
        $mission = new FleetMission();
        $mission->user_id = $user->id;
        $mission->mission_type = 15;
        $mission->save();

        // Run outcome selection many times
        $totalIterations = 500;
        $outcomes = [
            'combat' => 0,
            'resources' => 0,
            'ships' => 0,
            'nothing' => 0,
        ];

        $expeditionMission = resolve(ExpeditionMission::class);
        $reflection = new ReflectionClass($expeditionMission);
        $method = $reflection->getMethod('selectRandomOutcome');
        $method->setAccessible(true);

        for ($i = 0; $i < $totalIterations; $i++) {
            $outcome = $method->invoke($expeditionMission, $mission);

            if ($outcome === ExpeditionOutcomeType::BattlePirates || $outcome === ExpeditionOutcomeType::BattleAliens) {
                $outcomes['combat']++;
            } elseif ($outcome === ExpeditionOutcomeType::GainResources) {
                $outcomes['resources']++;
            } elseif ($outcome === ExpeditionOutcomeType::GainShips) {
                $outcomes['ships']++;
            } elseif ($outcome === ExpeditionOutcomeType::Failed) {
                $outcomes['nothing']++;
            }
        }

        // With the encounter gate at 20% (Discoverer halving removed),
        // combat should occur ~20% of the time and the three peaceful outcomes
        // (equal weights) should split the remaining ~80% evenly (~26.7% each).

        $combatRate = $outcomes['combat'] / $totalIterations;
        $resourceRate = $outcomes['resources'] / $totalIterations;
        $shipRate = $outcomes['ships'] / $totalIterations;
        $nothingRate = $outcomes['nothing'] / $totalIterations;

        echo "\n";
        echo "Outcome distribution for Discoverer:\n";
        echo "  Combat: {$outcomes['combat']} (" . round($combatRate * 100, 2) . "%)\n";
        echo "  Resources: {$outcomes['resources']} (" . round($resourceRate * 100, 2) . "%)\n";
        echo "  Ships: {$outcomes['ships']} (" . round($shipRate * 100, 2) . "%)\n";
        echo "  Nothing: {$outcomes['nothing']} (" . round($nothingRate * 100, 2) . "%)\n";

        // Combat should be less than any individual non-combat outcome
        $this->assertLessThan(
            $outcomes['resources'] + $outcomes['ships'] + $outcomes['nothing'],
            $outcomes['combat'] * 2,
            'Combat outcomes should be less common than non-combat outcomes combined'
        );

        // The gate chance should match the configured 20% (no Discoverer
        // multiplier). 500 samples at p=0.2, sd ~8.9: allow +/- 40.
        $this->assertGreaterThanOrEqual(60, $outcomes['combat'], 'Combat encounters should occur at roughly 20%');
        $this->assertLessThanOrEqual(140, $outcomes['combat'], 'Combat encounters should occur at roughly 20%');
    }
}
