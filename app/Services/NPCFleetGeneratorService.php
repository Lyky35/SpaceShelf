<?php

namespace OGame\Services;

use Exception;
use OGame\Facades\AppUtil;
use OGame\GameObjects\Models\Units\UnitCollection;

/**
 * NPCFleetGeneratorService - Generates NPC fleets for expedition battles.
 *
 * This service creates enemy fleets (pirates or aliens) based on:
 * - Player fleet composition and strength
 * - NPC type (pirates have lower tech, aliens have higher tech)
 * - Random variation to keep battles unpredictable
 *
 * Fleet sizing is fork-original (best-effort, NOT documented upstream):
 * 80% of encounters generate a fleet about the same size as the one sent
 * on the expedition, 10% generate a smaller fleet, and 10% a larger one.
 */
class NPCFleetGeneratorService
{
    /**
     * Generate an enemy fleet for an expedition battle.
     *
     * @param UnitCollection $playerFleet The player's expedition fleet
     * @param PlayerService $playerService The player service for tech level comparison
     * @param string $npcType 'pirate' or 'alien'
     * @return array{fleet: UnitCollection, player: NPCPlayerService}
     */
    public function generateEnemyFleet(UnitCollection $playerFleet, PlayerService $playerService, string $npcType): array
    {
        // Calculate total fleet value (sum of ship costs)
        $playerFleetValue = $this->calculateFleetValue($playerFleet);

        // Determine the player's maximum ship tier (for balancing)
        $playerMaxTier = $this->determinePlayerMaxShipTier($playerFleet);

        // Generate tech levels based on player's tech
        [$weaponTech, $shieldTech, $armorTech] = $this->generateNPCTechLevels($playerService, $npcType);

        // Create NPC player service
        $npcPlayer = new NPCPlayerService($npcType, $weaponTech, $shieldTech, $armorTech);

        // Fork-original sizing: the enemy fleet is a random collection
        // relative to the fleet sent on the expedition — 80% about the same
        // size, 10% smaller, 10% larger (see selectSizeBand/rollFleetValue).
        $sizeBand = $this->selectSizeBand();
        $npcFleetValue = $this->rollFleetValue($playerFleetValue, $sizeBand, $npcType);

        // Generate fleet composition from the rolled value
        $npcFleet = $this->generateMixedFleet($npcFleetValue, $npcType, $playerMaxTier);

        // Never send an empty fleet into battle: guarantee at least one
        // cheap combat ship so the encounter is always a real fight.
        if ($npcFleet->getAmount() === 0) {
            $fallbackType = $npcType === 'pirate' ? 'light_fighter' : 'heavy_fighter';
            try {
                $npcFleet->addUnit(app(ObjectService::class)->getShipObjectByMachineName($fallbackType), 1);
            } catch (Exception $e) {
                // Fallback ship not found; the battle engine handles an empty NPC fleet.
            }
        }

        return [
            'fleet' => $npcFleet,
            'player' => $npcPlayer,
        ];
    }

    /**
     * Calculate the total value of a fleet (sum of ship costs).
     *
     * @param UnitCollection $fleet
     * @return int
     */
    private function calculateFleetValue(UnitCollection $fleet): int
    {
        $totalValue = 0;

        foreach ($fleet->units as $unit) {
            $shipCost = $unit->unitObject->price->resources->sum();
            $totalValue += $shipCost * $unit->amount;
        }

        return (int)$totalValue;
    }

    /**
     * Determine the maximum ship tier in the player's fleet.
     * This ensures NPCs don't spawn ships significantly more advanced than what the player has.
     *
     * NOTE: colony_ship, solar_satellite, and recycler are EXCLUDED from tier calculation
     * because they never appear in expedition battles.
     *
     * Ship tiers (combat/cargo ships only):
     * - Tier 1: light_fighter, heavy_fighter, cruiser, small_cargo, large_cargo, espionage_probe
     * - Tier 2: battle_ship, battlecruiser, bomber
     * - Tier 3: destroyer
     * - Tier 4: deathstar
     *
     * @param UnitCollection $playerFleet
     * @return int Maximum tier (1-4)
     */
    private function determinePlayerMaxShipTier(UnitCollection $playerFleet): int
    {
        $maxTier = 1; // Default to tier 1 (basic ships)

        foreach ($playerFleet->units as $unit) {
            $machineName = $unit->unitObject->machine_name;

            // Skip non-combat support ships that never appear in expeditions
            if (in_array($machineName, ['colony_ship', 'solar_satellite', 'recycler'])) {
                continue;
            }

            // Tier 4: Deathstar (most advanced)
            if ($machineName === 'deathstar') {
                return 4; // Maximum tier, no need to check further
            }

            // Tier 3: Destroyer
            if ($machineName === 'destroyer') {
                $maxTier = max($maxTier, 3);
            }

            // Tier 2: Advanced combat ships
            if (in_array($machineName, ['battle_ship', 'battlecruiser', 'bomber'])) {
                $maxTier = max($maxTier, 2);
            }
        }

        return $maxTier;
    }

    /**
     * Generate NPC tech levels based on player's tech.
     *
     * Official OGame formula:
     * Pirates: Player tech - 3 levels (minimum 0)
     * Aliens: Player tech + 3 levels
     *
     * Note: Each tech level = +10% effectiveness, so ±3 levels = ±30% effectiveness
     *
     * Examples:
     * - Level 10 player: Pirates have 7, Aliens have 13
     * - Level 0 player: Pirates have 0, Aliens have 3
     *
     * @param PlayerService $playerService
     * @param string $npcType
     * @return array{int, int, int} [weapon, shield, armor]
     */
    private function generateNPCTechLevels(PlayerService $playerService, string $npcType): array
    {
        $playerWeapon = $playerService->getResearchLevel('weapon_technology');
        $playerShield = $playerService->getResearchLevel('shielding_technology');
        $playerArmor = $playerService->getResearchLevel('armor_technology');

        if ($npcType === 'pirate') {
            // Pirates: Player tech - 3 levels (minimum 0)
            $weaponTech = max(0, $playerWeapon - 3);
            $shieldTech = max(0, $playerShield - 3);
            $armorTech = max(0, $playerArmor - 3);
        } else {
            // Aliens: Player tech + 3 levels
            $weaponTech = $playerWeapon + 3;
            $shieldTech = $playerShield + 3;
            $armorTech = $playerArmor + 3;
        }

        return [$weaponTech, $shieldTech, $armorTech];
    }

    /**
     * Select the size band of the enemy fleet relative to the fleet sent on
     * the expedition (fork-original, best-effort, NOT documented upstream):
     *
     * - same (80%): a fleet about the same size or strength as the sent one
     * - smaller (10%): a clearly weaker fleet
     * - larger (10%): a clearly stronger fleet
     *
     * @return string 'same', 'smaller' or 'larger'
     */
    private function selectSizeBand(): string
    {
        /** @var string $band */
        $band = AppUtil::selectWeightedRandom([
            'same' => 80,
            'smaller' => 10,
            'larger' => 10,
        ]);

        return $band;
    }

    /**
     * Roll the enemy fleet value for the given size band (fork-original,
     * best-effort, NOT documented upstream). All bands are expressed as a
     * percentage of the sent fleet's total ship value:
     *
     * - same:    90-110% (about the same size or strength)
     * - smaller: 50-80%  (a weaker encounter)
     * - larger:  125-200% (a stronger encounter)
     *
     * The vanilla flavor distinction between the enemy types is kept:
     * pirates always round DOWN, aliens always round UP.
     *
     * @param int $playerFleetValue Total value of the sent fleet
     * @param string $sizeBand 'same', 'smaller' or 'larger'
     * @param string $npcType 'pirate' or 'alien'
     * @return int The rolled enemy fleet value
     */
    private function rollFleetValue(int $playerFleetValue, string $sizeBand, string $npcType): int
    {
        [$minPercent, $maxPercent] = match ($sizeBand) {
            'smaller' => [50, 80],
            'larger' => [125, 200],
            default => [90, 110],
        };

        $percent = random_int($minPercent, $maxPercent) / 100;

        if ($npcType === 'pirate') {
            // Pirates: Always round DOWN
            return (int)floor($playerFleetValue * $percent);
        }

        // Aliens: Always round UP
        return (int)ceil($playerFleetValue * $percent);
    }

    /**
     * Generate a fleet of ships based on allocated value.
     *
     * Composition pattern: NPCs have mostly Large Cargo with just a few
     * combat ships. Typical composition:
     * - 1-2 random combat ships (70% chance)
     * - 1 Espionage Probe (50% chance)
     * - Rest filled with Large Cargo
     *
     * @param int $allocatedValue Total value to spend on ships
     * @param string $npcType 'pirate' or 'alien'
     * @param int $playerMaxTier Player's maximum ship tier (1-4)
     * @return UnitCollection
     */
    private function generateMixedFleet(int $allocatedValue, string $npcType, int $playerMaxTier): UnitCollection
    {
        $objectService = app(ObjectService::class);
        $npcFleet = new UnitCollection();
        $remainingValue = $allocatedValue;

        // Add 1-2 random combat ships (optional, 70% chance)
        if (random_int(1, 100) <= 70) {
            $combatShipCount = random_int(1, 2);

            // Select combat ships based on NPC type and player tier
            if ($npcType === 'pirate') {
                $possibleCombatShips = ['light_fighter', 'heavy_fighter', 'cruiser'];
                if ($playerMaxTier >= 2) {
                    $possibleCombatShips[] = 'battle_ship';
                }
            } else {
                // Aliens get stronger ships
                $possibleCombatShips = ['heavy_fighter', 'cruiser', 'battlecruiser'];
                if ($playerMaxTier >= 2) {
                    $possibleCombatShips[] = 'battle_ship';
                }
                if ($playerMaxTier >= 3) {
                    $possibleCombatShips[] = 'destroyer';
                    $possibleCombatShips[] = 'reaper';
                    $possibleCombatShips[] = 'pathfinder';
                }
            }

            // Add 1-2 combat ships
            for ($i = 0; $i < $combatShipCount; $i++) {
                $shipType = $possibleCombatShips[array_rand($possibleCombatShips)];
                try {
                    $ship = $objectService->getShipObjectByMachineName($shipType);
                    $shipCost = $ship->price->resources->sum();
                    if ($remainingValue >= $shipCost) {
                        $npcFleet->addUnit($ship, 1);
                        $remainingValue -= $shipCost;
                    }
                } catch (Exception $e) {
                    // Ship not found, skip
                }
            }
        }

        // Add 1 Espionage Probe (optional, 50% chance)
        if (random_int(1, 100) <= 50) {
            try {
                $probe = $objectService->getShipObjectByMachineName('espionage_probe');
                $probeCost = $probe->price->resources->sum();
                if ($remainingValue >= $probeCost) {
                    $npcFleet->addUnit($probe, 1);
                    $remainingValue -= $probeCost;
                }
            } catch (Exception $e) {
                // Probe not found, skip
            }
        }

        // Fill the rest with Large Cargo (this is the bulk of the fleet)
        try {
            $largeCargo = $objectService->getShipObjectByMachineName('large_cargo');
            $cargoCost = $largeCargo->price->resources->sum();
            $cargoCount = (int)floor($remainingValue / $cargoCost);

            if ($cargoCount > 0) {
                $npcFleet->addUnit($largeCargo, $cargoCount);
            }
        } catch (Exception $e) {
            // Large Cargo not found, try Small Cargo as fallback
            try {
                $smallCargo = $objectService->getShipObjectByMachineName('small_cargo');
                $cargoCost = $smallCargo->price->resources->sum();
                $cargoCount = (int)floor($remainingValue / $cargoCost);

                if ($cargoCount > 0) {
                    $npcFleet->addUnit($smallCargo, $cargoCount);
                }
            } catch (Exception $e) {
                // Even small cargo failed
            }
        }

        return $npcFleet;
    }
}
