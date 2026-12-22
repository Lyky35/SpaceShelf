<?php

namespace OGame\GameMissions;

use Exception;
use Illuminate\Support\Facades\DB;
use OGame\Enums\DarkMatterTransactionType;
use OGame\Enums\FleetMissionStatus;
use OGame\Enums\FleetSpeedType;
use OGame\Enums\HighscoreTypeEnum;
use OGame\Facades\AppUtil;
use OGame\GameMessages\ExpeditionBattleAliens;
use OGame\GameMessages\ExpeditionBattlePirates;
use OGame\GameMessages\ExpeditionFailed;
use OGame\GameMessages\ExpeditionFailedAndDelay;
use OGame\GameMessages\ExpeditionFailedAndSpeedup;
use OGame\GameMessages\ExpeditionGainDarkMatter;
use OGame\GameMessages\ExpeditionGainItem;
use OGame\GameMessages\ExpeditionGainResources;
use OGame\GameMessages\ExpeditionGainShips;
use OGame\GameMessages\ExpeditionLossOfFleet;
use OGame\GameMessages\ExpeditionMerchantFound;
use OGame\GameMissions\Abstracts\GameMission;
use OGame\GameMissions\BattleEngine\Models\AttackerFleet;
use OGame\GameMissions\BattleEngine\Models\BattleResult;
use OGame\GameMissions\BattleEngine\Models\DefenderFleet;
use OGame\GameMissions\BattleEngine\RustBattleEngine;
use OGame\GameMissions\Models\ExpeditionOutcomeType;
use OGame\GameMissions\Models\MissionPossibleStatus;
use OGame\GameObjects\Models\ShipObject;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\BattleReport;
use OGame\Models\Enums\PlanetType;
use OGame\Models\Enums\ResourceType;
use OGame\Models\FleetMission;
use OGame\Models\Highscore;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Models\User;
use OGame\Services\Auction\AuctionCatalog;
use OGame\Services\CharacterClassService;
use OGame\Services\ChatService;
use OGame\Services\CombatStatsService;
use OGame\Services\DarkMatterService;
use OGame\Services\DebrisFieldService;
use OGame\Services\MerchantService;
use OGame\Services\NPCFleetGeneratorService;
use OGame\Services\NPCPlanetService;
use OGame\Services\NPCPlayerService;
use OGame\Services\ObjectService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use OGame\Services\SettingsService;
use RuntimeException;

class ExpeditionMission extends GameMission
{
    protected static string $name = 'Expedition';
    protected static int $typeId = 15;
    protected static bool $hasReturnMission = true;
    protected static FleetSpeedType $fleetSpeedType = FleetSpeedType::peaceful;
    protected static FleetMissionStatus $friendlyStatus = FleetMissionStatus::Neutral;

    /**
     * Get configurable outcome weights based on community research.
     * Each outcome has a weight (representing relative probability).
     * Weights are loaded from database settings to allow dynamic event configuration.
     *
     * Note: the pirates/aliens weights no longer control HOW OFTEN combat
     * happens — that is the expedition_combat_encounter_chance gate in
     * selectRandomOutcome(). They only split an encounter between the two
     * enemy types (e.g. 3.0 vs 1.5 = 2:1 pirates:aliens).
     *
     * @param FleetMission $mission The fleet mission to get outcome weights for
     * @return array<string, float>
     */
    protected function getOutcomeWeights(FleetMission $mission): array
    {
        $settingsService = app(SettingsService::class);

        $weights = [
            'dark_matter' => $settingsService->expeditionWeightDarkMatter(),
            'ships' => $settingsService->expeditionWeightShips(),
            'resources' => $settingsService->expeditionWeightResources(),
            'delay' => $settingsService->expeditionWeightDelay(),
            'speedup' => $settingsService->expeditionWeightSpeedup(),
            'nothing' => $settingsService->expeditionWeightNothing(),
            'black_hole' => $settingsService->expeditionWeightBlackHole(),
            'pirates' => $settingsService->expeditionWeightPirates(),
            'aliens' => $settingsService->expeditionWeightAliens(),
            'merchant' => $settingsService->expeditionWeightMerchant(),
            'items' => $settingsService->expeditionWeightItems(),
        ];

        return $weights;
    }

    /**
     * @inheritdoc
     */
    public function startMissionSanityChecks(PlanetService $planet, Coordinate $targetCoordinate, PlanetType $targetType, UnitCollection $units, Resources $resources): void
    {
        parent::startMissionSanityChecks($planet, $targetCoordinate, $targetType, $units, $resources);
        // Check if there are enough expedition slots available.
        $player = $planet->getPlayer();
        if ($player === null) {
            throw new Exception('Expedition mission origin planet has no owner.');
        }
        if ($player->getExpeditionSlotsInUse() >= $player->getExpeditionSlotsMax()) {
            throw new Exception('You are conducting too many expeditions at the same time.');
        }

        // Check if there is at least one non-espionage unit in the fleet.
        if (!$units->hasNonEspionageUnit()) {
            throw new Exception('An expedition must consist of at least one ship.');
        }
    }

    /**
     * @inheritdoc
     */
    public function isMissionPossible(PlanetService $planet, Coordinate $targetCoordinate, PlanetType $targetType, UnitCollection $units): MissionPossibleStatus
    {
        $parentCheck = parent::isMissionPossible($planet, $targetCoordinate, $targetType, $units);
        if (!$parentCheck->possible) {
            return $parentCheck;
        }

        if ($targetType === PlanetType::DebrisField) {
            return new MissionPossibleStatus(false);
        }

        // Expedition mission is only possible for position 16.
        if ($targetCoordinate->position !== 16) {
            return new MissionPossibleStatus(false);
        }

        // Only possible if player has astrophysics research level 1 or higher.
        $player = $planet->getPlayer();
        if ($player === null) {
            return new MissionPossibleStatus(false);
        }
        if ($player->getResearchLevel('astrophysics') <= 0) {
            return new MissionPossibleStatus(false, __('Fleets cannot be sent to this target. You have to research Astrophysics first.'));
        }

        // If all checks pass, the mission is possible.
        return new MissionPossibleStatus(true);
    }

    /**
     * @inheritdoc
     * @throws Exception
     */
    protected function processArrival(FleetMission $mission): void
    {
        // Get the units of the mission.
        $units = $this->fleetMissionService->getFleetUnits(mission: $mission);

        $returnResources = new Resources(0, 0, 0, 0);

        // This is the additional time that is added to the return mission's arrival time.
        // This can be either a positive number (delay) or a negative number (speedup).
        $additionalReturnTripTime = 0;

        // If the mission is not processed yet, we need to process the outcome.
        // Select a random outcome based on configuration and weights
        $outcome = $this->selectRandomOutcome($mission);

        switch ($outcome) {
            case ExpeditionOutcomeType::Failed:
                $this->processExpeditionFailedOutcome($mission);
                break;
            case ExpeditionOutcomeType::FailedAndDelay:
                $additionalReturnTripTime = $this->processExpeditionFailedAndDelayOutcome($mission);
                break;
            case ExpeditionOutcomeType::FailedAndSpeedup:
                $additionalReturnTripTime = $this->processExpeditionFailedAndSpeedupOutcome($mission);
                break;
            case ExpeditionOutcomeType::GainShips:
                $foundUnits = $this->processExpeditionGainShipsOutcome($mission);
                if ($foundUnits->getAmount() > 0) {
                    $units->addCollection($foundUnits);
                } else {
                    // No ships could be granted for this fleet -> treat as Failed
                    $this->processExpeditionFailedOutcome($mission);
                }
                break;
            case ExpeditionOutcomeType::GainDarkMatter:
                $this->processExpeditionGainDarkMatterOutcome($mission);
                break;
            case ExpeditionOutcomeType::GainResources:
                $returnResources = $this->processExpeditionGainResourcesOutcome($mission);
                break;
            case ExpeditionOutcomeType::GainMerchantTrade:
                $this->processExpeditionGainMerchantTradeOutcome($mission);
                break;
            case ExpeditionOutcomeType::GainItems:
                $this->processExpeditionGainItemOutcome($mission);
                break;
            case ExpeditionOutcomeType::LossOfFleet:
                $units = $this->processExpeditionLossOfFleetOutcome($mission);
                break;
            case ExpeditionOutcomeType::BattlePirates:
                [$units, $returnResources] = $this->processExpeditionBattleOutcome($mission, 'pirate');
                break;
            case ExpeditionOutcomeType::BattleAliens:
                [$units, $returnResources] = $this->processExpeditionBattleOutcome($mission, 'alien');
                break;
        }

        // Mark the arrival mission as processed
        $mission->processed = 1;
        $mission->save();

        // Create and start the return mission.
        // Add parent mission resources to any resources found during expedition.
        $totalResources = new Resources(
            $mission->metal + $returnResources->metal->get(),
            $mission->crystal + $returnResources->crystal->get(),
            $mission->deuterium + $returnResources->deuterium->get(),
            0
        );
        $this->startReturn($mission, $totalResources, $units, $additionalReturnTripTime);
    }

    /**
     * @inheritdoc
     */
    protected function processReturn(FleetMission $mission): void
    {
        if ($mission->planet_id_to === null) {
            throw new RuntimeException('Expedition return mission has no target planet.');
        }
        $target_planet = $this->planetServiceFactory->make($mission->planet_id_to, true);
        if ($target_planet === null) {
            throw new RuntimeException('Expedition return mission target planet does not exist.');
        }
        $targetPlayer = $target_planet->getPlayer();
        if ($targetPlayer === null) {
            throw new RuntimeException('Expedition return mission target planet has no owner.');
        }

        // Expedition mission: add back the units to the source planet.
        $target_planet->addUnits($this->fleetMissionService->getFleetUnits($mission));

        // Add resources to the origin planet (if any).
        $return_resources = $this->fleetMissionService->getResources($mission);
        if ($return_resources->any()) {
            $target_planet->addResources($return_resources);
        }

        // Send message to player that the return mission has arrived.
        $this->sendFleetReturnMessage($mission, $targetPlayer);

        // Mark the return mission as processed
        $mission->processed = 1;
        $mission->save();
    }

    /**
     * Process the expedition failed outcome.
     * @param FleetMission $mission
     * @return void
     */
    private function processExpeditionFailedOutcome(FleetMission $mission): void
    {
        // Load the mission owner user
        $player = $this->playerServiceFactory->make($mission->user_id, true);

        // Send a message to the player with the failure outcome.
        $message_variation_id = ExpeditionFailed::getRandomMessageVariationId();
        $this->messageService->sendSystemMessageToPlayer($player, ExpeditionFailed::class, ['message_variation_id' => $message_variation_id]);

        // Variation 9 is the super nova photo entry — shout the "Best Picture Of
        // The Universe" candidate into the public universe chat (fork-original)
        // and record the photo as a daily contest entry.
        if ($message_variation_id === 9) {
            resolve(ChatService::class)->announceExpeditionBestPicture($player->getUsername());
            $this->recordBestPictureEntry($mission);
        }
    }

    /**
     * Record an expedition super-nova photo (ExpeditionFailed variation 9) as
     * a "Best Picture Of The Universe" contest entry (fork-original). The
     * daily spaceshelf:scheduler:award-best-picture-winner draw consumes one
     * undrawn entry per run, grants a random catalog item and announces the
     * winner in the public chat.
     *
     * @param FleetMission $mission
     * @return void
     */
    private function recordBestPictureEntry(FleetMission $mission): void
    {
        DB::table('expedition_best_picture_entries')->insert([
            'user_id' => $mission->user_id,
            'captured_at' => now(),
        ]);
    }

    /**
     * Process the expedition failed and delay outcome.
     * @param FleetMission $mission
     * @return int
     */
    private function processExpeditionFailedAndDelayOutcome(FleetMission $mission): int
    {
        // Load the mission owner user
        $player = $this->playerServiceFactory->make($mission->user_id, true);

        // Select delay factor (2x/3x/5x holding time) with weights 89%/10%/1%.
        $selectedMultiplier = (int)AppUtil::selectWeightedRandom([2 => 89, 3 => 10, 5 => 1]);

        // Calculate base additional return trip time based on holding time
        // Formula: Base Delay = Delay factor × Holding time
        $baseAdditionalReturnTripTime = $mission->time_holding * $selectedMultiplier;

        // Apply universe fleet speed modifier
        // Formula: Actual Delay = Base Delay / Fleet Speed
        // Expeditions use peaceful fleet speed
        $fleetSpeed = $this->settings->fleetSpeedPeaceful();
        $additionalReturnTripTime = intval($baseAdditionalReturnTripTime / $fleetSpeed);

        // Send a message to the player with the failure and delay outcome
        $message_variation_id = ExpeditionFailedAndDelay::getRandomMessageVariationId();
        $this->messageService->sendSystemMessageToPlayer($player, ExpeditionFailedAndDelay::class, ['message_variation_id' => $message_variation_id]);

        return $additionalReturnTripTime;
    }

    /**
     * Process the expedition failed and speedup outcome.
     * @param FleetMission $mission
     * @return int
     */
    private function processExpeditionFailedAndSpeedupOutcome(FleetMission $mission): int
    {
        // Load the mission owner user
        $player = $this->playerServiceFactory->make($mission->user_id, true);

        // Pick a random speedup percentage between 5% and 30%.
        $additionalReturnTripTimePercentage = random_int(5, 10);

        // Calculate one way mission duration.
        $onewayMissionDuration = ($mission->time_arrival - $mission->time_departure) + $mission->time_holding;

        // Calculate the subtraction from the return trip time in seconds based on the mission's original duration + holding time.
        // Note: this value is negative on purpose, so it will be subtracted from the default return trip time.
        $additionalReturnTripTime = -intval($onewayMissionDuration * ($additionalReturnTripTimePercentage / 100));

        // Send a message to the player with the failure and speedup outcome.
        $message_variation_id = ExpeditionFailedAndSpeedup::getRandomMessageVariationId();
        $this->messageService->sendSystemMessageToPlayer($player, ExpeditionFailedAndSpeedup::class, ['message_variation_id' => $message_variation_id]);

        return $additionalReturnTripTime;
    }

    /**
     * Process the expedition gain resources outcome.
     * @param FleetMission $mission
     * @return Resources
     */
    private function processExpeditionGainResourcesOutcome(FleetMission $mission): Resources
    {
        // Load the mission owner user
        $player = $this->playerServiceFactory->make($mission->user_id, true);
        $resourcesFound = new Resources(0, 0, 0, 0);

        // Get max cargo capacity of the fleet.
        $units = $this->fleetMissionService->getFleetUnits(mission: $mission);
        $totalCargoCapacity = $units->getTotalCargoCapacity($player);

        // Subtract resources already in cargo from parent mission
        $resourcesInCargo = $mission->metal + $mission->crystal + $mission->deuterium;
        $maxCargoCapacity = $totalCargoCapacity - $resourcesInCargo;

        // Determine find variant (normal/rare/exceptional) and apply its reward multiplier.
        $variantData = $this->selectExpeditionFindVariant();
        $variant = $variantData['variant'];

        // Determine the max resource find and scale by the variant multiplier and the
        // fork-original expedition duration bonus (see expeditionDurationMultiplier()).
        $maxResourceFind = (int)($this->determineMaxResourceFind($mission) * $variantData['multiplier'] * $this->expeditionDurationMultiplier($mission));

        // Determine the resource type: metal, crystal or deuterium.
        $cargoCapacityConstrainedAmount = 0;
        $resource_type_int = random_int(0, 2);
        switch ($resource_type_int) {
            case 0:
                $resource_type = ResourceType::Metal;

                $cargoCapacityConstrainedAmount = min($maxCargoCapacity, $maxResourceFind);
                $resourcesFound->metal->set($cargoCapacityConstrainedAmount);
                break;
            case 1:
                $resource_type = ResourceType::Crystal;

                $adjustedMaxResourceFind = $maxResourceFind * (2 / 3);
                $cargoCapacityConstrainedAmount = min($maxCargoCapacity, $adjustedMaxResourceFind);
                $resourcesFound->crystal->set($cargoCapacityConstrainedAmount);
                break;
            case 2:
                $resource_type = ResourceType::Deuterium;

                $adjustedMaxResourceFind = $maxResourceFind * (1 / 3);
                $cargoCapacityConstrainedAmount = min($maxCargoCapacity, $adjustedMaxResourceFind);
                $resourcesFound->deuterium->set($cargoCapacityConstrainedAmount);
                break;
        }

        // Send a message to the player with the resources found outcome.
        // The message tier matches the rolled variant even when the cargo capacity caps the
        // payout: as in the original game, the message describes the size of the discovery,
        // not the amount the fleet was able to carry home.
        $message_variation_id = ExpeditionGainResources::getRandomMessageVariationIdForVariant($variant);
        $this->messageService->sendSystemMessageToPlayer($player, ExpeditionGainResources::class, ['message_variation_id' => $message_variation_id, 'resource_type' => $resource_type->value, 'resource_amount' => $cargoCapacityConstrainedAmount]);

        return $resourcesFound;
    }

    /**
     * Process the expedition gain ships outcome.
     * @param FleetMission $mission
     * @return UnitCollection
     */
    private function processExpeditionGainShipsOutcome(FleetMission $mission): UnitCollection
    {
        // Load the mission owner user
        $player = $this->playerServiceFactory->make($mission->user_id, true);

        // Get the expedition fleet units to determine what ships can be found
        $fleetUnits = $this->fleetMissionService->getFleetUnits(mission: $mission);
        $objectService = app(ObjectService::class);

        // Define expedition hierarchy levels (eligibility + ceiling).
        // Pathfinder requires Cruiser (level 4), Reaper requires Destroyer or Reaper (level 8+9).
        $expeditionLevels = [
            1 => ['small_cargo', 'light_fighter', 'espionage_probe'],
            2 => ['large_cargo'],
            3 => ['heavy_fighter'],
            4 => ['cruiser'],
            5 => ['pathfinder'], // Requires Cruiser in fleet
            6 => ['battle_ship'],
            7 => ['battlecruiser'],
            8 => ['bomber'],
            9 => ['destroyer'],
            10 => ['reaper'], // Requires Destroyer or Reaper in fleet
        ];

        // Helper function to find which level a ship belongs to
        $getShipLevel = function ($shipMachineName) use ($expeditionLevels) {
            foreach ($expeditionLevels as $level => $ships) {
                if (in_array($shipMachineName, $ships)) {
                    return $level;
                }
            }
            return 0;
        };

        // Find the highest expedition level in the fleet
        $maxExpeditionLevel = 0;
        foreach ($fleetUnits->units as $unit) {
            if ($unit->unitObject instanceof ShipObject) {
                $shipMachineName = $unit->unitObject->machine_name;
                $shipLevel = $getShipLevel($shipMachineName);
                if ($shipLevel > 0) {
                    $maxExpeditionLevel = max($maxExpeditionLevel, $shipLevel);
                }
            }
        }

        // If no expedition-capable ships found, default to level 1
        if ($maxExpeditionLevel === 0) {
            $maxExpeditionLevel = 1;
        }

        // Collect all ships that can be found up to one tier above the highest tier present,
        // capped at the highest defined tier.
        $highestDefinedLevel = max(array_keys($expeditionLevels));
        $maxFindLevel = min($maxExpeditionLevel + 1, $highestDefinedLevel);

        $possibleShipMachineNames = [];
        for ($level = 1; $level <= $maxFindLevel; $level++) {
            $possibleShipMachineNames = array_merge($possibleShipMachineNames, $expeditionLevels[$level]);
        }

        // Get ship objects for the possible ships
        $possibleShips = [];
        foreach ($possibleShipMachineNames as $machineName) {
            try {
                $ship = $objectService->getShipObjectByMachineName($machineName);
                $possibleShips[] = $ship;
            } catch (Exception $e) {
                // Ship not found. Skip it.
                continue;
            }
        }

        // Filter out class-specific ships if fleet doesn't meet requirements
        // Pathfinder: requires at least Cruiser tier (level 4) or higher
        // Reaper: requires at least Destroyer tier (level 9) or higher
        $possibleShips = array_filter($possibleShips, function ($ship) use ($maxExpeditionLevel) {
            // Pathfinder requires expedition level 4 or higher (Cruiser tier)
            if ($ship->machine_name === 'pathfinder' && $maxExpeditionLevel < 4) {
                return false;
            }
            // Reaper requires expedition level 9 or higher (Destroyer tier)
            if ($ship->machine_name === 'reaper' && $maxExpeditionLevel < 9) {
                return false;
            }
            return true;
        });

        // If no ships can be found at all for this fleet composition, just return empty.
        // The caller will decide how to message (fallback to Failed).
        if (empty($possibleShips)) {
            return new UnitCollection();
        }

        // Get max cargo capacity of the fleet.
        $units = $this->fleetMissionService->getFleetUnits(mission: $mission);
        $totalCargoCapacity = $units->getTotalCargoCapacity($player);

        // Subtract resources already in cargo from parent mission
        $resourcesInCargo = $mission->metal + $mission->crystal + $mission->deuterium;
        $maxCargoCapacity = $totalCargoCapacity - $resourcesInCargo;

        // Determine find variant (normal/rare/exceptional) and apply its reward multiplier.
        // The message tier matches the rolled variant even when the cargo capacity caps the
        // payout: as in the original game, the message describes the size of the discovery,
        // not the amount the fleet was able to carry home.
        $variantData = $this->selectExpeditionFindVariant();
        $variant = $variantData['variant'];

        // Determine the max ship find and scale by the variant multiplier and the
        // fork-original expedition duration bonus (see expeditionDurationMultiplier()).
        $maxShipFind = (int)($this->determineMaxShipFind($mission) * $variantData['multiplier'] * $this->expeditionDurationMultiplier($mission));
        $cargoCapacityConstrainedAmount = min($maxCargoCapacity, $maxShipFind);

        // Select 1-6 random ship types from possible ships.
        $num_ship_types = min(random_int(1, 6), count($possibleShips));
        shuffle($possibleShips);
        $selectedShips = array_slice($possibleShips, 0, $num_ship_types);

        // Distribute resources per ship type with randomness (up to 75% variance), last ship gets the remainder.
        // E.g. if there are 500k resources to find and 3 ship types, the actual ship amount found might look like this:
        // Ship type 1: 150k / 4k cost per ship = 37 ships (rounded down)
        // Ship type 2: 250k / 10k cost per ship = 25 ships
        // Ship type 3: 100k / 20k cost per ship = 5 ships
        // The distribution is random, so it will look different each time.
        $remainingResources = $cargoCapacityConstrainedAmount;
        $numShips = count($selectedShips);
        $averageResourcePerShip = $cargoCapacityConstrainedAmount / $numShips;

        $units = new UnitCollection();
        foreach ($selectedShips as $i => $ship) {
            $shipPrice = $ship->price->resources->sum();

            if ($i < $numShips - 1) {
                // For all but the last ship, allocate a random portion (25% to 175%) of the average share
                $minResources = $averageResourcePerShip * 0.25;
                $maxResources = $averageResourcePerShip * 1.75;
                $randomResources = min(
                    $remainingResources,
                    random_int((int)round($minResources), (int)round($maxResources))
                );
            } else {
                // Last ship gets all remaining resources
                $randomResources = $remainingResources;
            }

            $amount = (int)floor($randomResources / $shipPrice);
            if ($amount > 0) {
                $units->addUnit($ship, $amount);
            }

            $remainingResources -= $randomResources;
            if ($remainingResources < 0) {
                $remainingResources = 0;
            }
        }

        if (empty($units->units)) {
            $cheapest = $units->findCheapestShip($possibleShips);

            if ($cheapest !== null && $cargoCapacityConstrainedAmount >= $cheapest->price->resources->sum()) {
                $units->addUnit($cheapest, 1);
            }
        }

        // If still empty here (no eligible or affordable ships), return empty.
        // Caller will handle fallback messaging.
        if (empty($units->units)) {
            return new UnitCollection();
        }

        // Convert units to array with key "unit_<unit_id>" and value as amount.
        $message_params = [];
        foreach ($units->units as $unit) {
            $message_params['unit_' . $unit->unitObject->id] = $unit->amount;
        }

        // Send a message to the player with the units found outcome.
        // Choose a message variation id matching the find variant (normal/rare/exceptional).
        $message_variation_id = ExpeditionGainShips::getRandomMessageVariationIdForVariant($variant);
        $this->messageService->sendSystemMessageToPlayer($player, ExpeditionGainShips::class, ['message_variation_id' => $message_variation_id] + $message_params);

        return $units;
    }

    /**
     * Process the expedition gain dark matter outcome.
     * @param FleetMission $mission
     * @return void
     */
    private function processExpeditionGainDarkMatterOutcome(FleetMission $mission): void
    {
        // Load the mission owner user
        $player = $this->playerServiceFactory->make($mission->user_id, true);

        // In the original game a Pathfinder in the expedition fleet doubles
        // the positive finds, and the dark matter find is a positive find,
        // so Pathfinder fleets earn the higher (pathfinder) DM band below.
        $fleetUnits = $this->fleetMissionService->getFleetUnits(mission: $mission);
        $hasPathfinder = $fleetUnits->hasUnit(ObjectService::getShipObjectByMachineName('pathfinder'));

        // Determine find variant (normal/rare/exceptional) and apply its reward multiplier.
        $variantData = $this->selectExpeditionFindVariant();
        $variant = $variantData['variant'];

        // Astrophysics research boosts dark matter finds by 25% per research level.
        $astroLevel = $player->getResearchLevel('astrophysics');

        // Calculate Dark Matter reward and scale by the variant multiplier.
        $darkMatterService = app(DarkMatterService::class);
        $darkMatterAmount = (int)($darkMatterService->calculateExpeditionReward($hasPathfinder, $astroLevel) * $variantData['multiplier']);

        // Apply dark matter rewards multiplier from settings.
        $settingsService = app(SettingsService::class);
        $darkMatterMultiplier = $settingsService->expeditionRewardMultiplierDarkMatter();
        $darkMatterAmount = (int)($darkMatterAmount * $darkMatterMultiplier);

        // Credit Dark Matter to player
        $user = User::find($mission->user_id);
        if ($user === null) {
            logger()->error("User not found for expedition Dark Matter reward: user_id={$mission->user_id}");
            return;
        }

        $darkMatterService->credit(
            $user,
            $darkMatterAmount,
            DarkMatterTransactionType::EXPEDITION->value,
            'Dark Matter found during expedition'
        );

        $message_variation_id = ExpeditionGainDarkMatter::getRandomMessageVariationIdForVariant($variant);
        $this->messageService->sendSystemMessageToPlayer($player, ExpeditionGainDarkMatter::class, [
            'message_variation_id' => $message_variation_id,
            'dark_matter_amount' => $darkMatterAmount
        ]);
    }

    /**
     * Process the expedition gain merchant trade outcome.
     * @param FleetMission $mission
     * @return void
     */
    private function processExpeditionGainMerchantTradeOutcome(FleetMission $mission): void
    {
        // Load the mission owner user
        $player = $this->playerServiceFactory->make($mission->user_id, true);

        // Call a merchant for the player (or improve existing merchant rates)
        // Behavior:
        // - If no merchant active: calls a random resource trader (metal/crystal/deuterium)
        // - If merchant already active: keeps same type, improves rates (never worsens)
        MerchantService::addExpeditionBonus($player);

        // Send a message to the player with the merchant found outcome
        $message_variation_id = ExpeditionMerchantFound::getRandomMessageVariationId();
        $this->messageService->sendSystemMessageToPlayer($player, ExpeditionMerchantFound::class, ['message_variation_id' => $message_variation_id]);
    }

    /**
     * Process the expedition gain item outcome.
     * @param FleetMission $mission
     * @return void
     */
    private function processExpeditionGainItemOutcome(FleetMission $mission): void
    {
        // Load the mission owner user
        $player = $this->playerServiceFactory->make($mission->user_id, true);

        // Grant one shop-catalog item, rolled with the same tier split the
        // auction house uses for its rounds (70% bronze / 25% silver / 5% gold).
        $roll = random_int(1, 100);
        $tier = $roll <= 70 ? 'bronze' : ($roll <= 95 ? 'silver' : 'gold');
        $pool = array_keys(array_filter(
            AuctionCatalog::items(),
            static fn (array $item): bool => $item['tier'] === $tier
        ));
        $itemKey = $pool[random_int(0, count($pool) - 1)];
        $itemVersion = 1;

        // Same grant pattern the auction winner uses: log the movement, then
        // upsert the holding. 'loot' is the expedition's movement kind — the
        // CHECK constraint ties every kind to its source (auction round, use
        // request, import offer), and deep space is this grant's source.
        $holding = ['user_id' => $player->getId(), 'item_key' => $itemKey, 'item_version' => $itemVersion];
        DB::table('item_movements')->insert($holding + ['kind' => 'loot', 'quantity_delta' => 1]);
        DB::table('player_items')->insertOrIgnore($holding + ['quantity' => 0]);
        DB::table('player_items')->where($holding)->increment('quantity');

        // Send a message to the player naming the item found. Variation ids
        // are pinned per grant source (see the ExpeditionGainItem docblock):
        // peaceful finds always use variation 1.
        $this->messageService->sendSystemMessageToPlayer($player, ExpeditionGainItem::class, [
            'message_variation_id' => 1,
            'item' => AuctionCatalog::display($itemKey, $itemVersion)['name'],
        ]);
    }

    /**
     * Process the expedition loss of fleet outcome.
     * @param FleetMission $mission
     * @return UnitCollection
     */
    private function processExpeditionLossOfFleetOutcome(FleetMission $mission): UnitCollection
    {
        // Load the mission owner user
        $player = $this->playerServiceFactory->make($mission->user_id, true);

        // The whole fleet counts towards the "military lost" highscore stat.
        $combatStatsService = resolve(CombatStatsService::class);
        $combatStatsService->addLost($mission->user_id, $this->fleetMissionService->getFleetUnits($mission));

        // Send a message to the player with the fleet destroyed outcome.
        $message_variation_id = ExpeditionLossOfFleet::getRandomMessageVariationId();
        $this->messageService->sendSystemMessageToPlayer($player, ExpeditionLossOfFleet::class, ['message_variation_id' => $message_variation_id]);

        // Return empty unit collection as the whole fleet is destroyed.
        return new UnitCollection();
    }

    /**
     * Process expedition battle outcome (pirates or aliens).
     *
     * @param FleetMission $mission
     * @param string $npcType 'pirate' or 'alien'
     * @return array{UnitCollection, Resources} [surviving units, loot resources]
     * @throws Exception
     */
    private function processExpeditionBattleOutcome(FleetMission $mission, string $npcType): array
    {
        // Load the mission owner
        $player = $this->playerServiceFactory->make($mission->user_id, true);

        // Get player's expedition fleet
        $playerFleet = $this->fleetMissionService->getFleetUnits($mission);

        // Generate NPC fleet
        $npcFleetGenerator = app(NPCFleetGeneratorService::class);
        $npcData = $npcFleetGenerator->generateEnemyFleet($playerFleet, $player, $npcType);
        $npcFleet = $npcData['fleet'];
        $npcPlayer = $npcData['player'];

        // Get origin planet for battle context
        if ($mission->planet_id_from === null) {
            throw new RuntimeException('Expedition mission has no origin planet.');
        }
        $originPlanet = $this->planetServiceFactory->make($mission->planet_id_from, true);
        if ($originPlanet === null) {
            throw new RuntimeException('Expedition mission origin planet does not exist.');
        }

        // Create NPC planet service for the battle
        $npcPlanetService = new NPCPlanetService(
            $this->playerServiceFactory,
            $this->settings,
            $npcPlayer,
            $npcFleet,
            $originPlanet->getPlanetId()
        );

        // Run the battle with player as attacker and NPC as defender
        // NPC battles don't have ACS defend fleets, just the NPC's forces
        $defenders = [DefenderFleet::fromPlanet($npcPlanetService)];

        // Create AttackerFleet for the player's expedition fleet
        $attackerFleet = new AttackerFleet();
        $attackerFleet->units = $playerFleet;
        $attackerFleet->player = $player;
        $attackerFleet->fleetMissionId = $mission->id;
        $attackerFleet->ownerId = $mission->user_id;
        $attackerFleet->cargoResources = new Resources(0, 0, 0, 0);
        $attackerFleet->isInitiator = true;
        $attackerFleet->fleetMission = $mission;

        $battleEngine = new RustBattleEngine(
            [$attackerFleet],
            $npcPlanetService,
            $defenders,
            $this->settings
        );

        $battleResult = $battleEngine->simulateBattle();

        // Own losses count towards the "military lost" highscore stat; NPC
        // kills are not credited ("destroyed" tracks player units only,
        // best-effort - vanilla expedition NPC accounting is not observable).
        $combatStatsService = resolve(CombatStatsService::class);
        $combatStatsService->addLost($mission->user_id, $battleResult->attackerUnitsLost);

        // Create battle report for expedition battle
        // Note: Battle report uses origin planet coordinates, not deep space position 16
        $reportId = $this->createExpeditionBattleReport($player, $npcPlayer, $originPlanet, $battleResult);

        // Create debris field for expedition battles at position 16 (deep space)
        // Expedition battles create debris fields that can only be collected by Pathfinders (Discoverer class)
        if ($mission->galaxy_to === null || $mission->system_to === null) {
            throw new RuntimeException('Expedition mission has no target coordinate.');
        }
        $expeditionCoords = new Coordinate($mission->galaxy_to, $mission->system_to, 16);
        $debrisFieldService = resolve(DebrisFieldService::class);
        $debrisFieldService->loadOrCreateForCoordinates($expeditionCoords);

        // Calculate expedition debris: 10% of battle losses (not the standard 30%)
        // Use the same logic as normal battles but with 10% rate instead of settings percentage
        $expeditionDebrisRate = 0.10; // 10% for expeditions
        $deuteriumOn = $this->settings->debrisFieldDeuteriumOn();

        // Calculate debris from all units lost in battle (attacker + defender)
        $allUnitsLost = clone $battleResult->attackerUnitsLost;
        foreach ($battleResult->defenderUnitsLost->units as $unit) {
            $allUnitsLost->addUnit($unit->unitObject, $unit->amount);
        }

        $metal = 0;
        $crystal = 0;
        $deuterium = 0;

        foreach ($allUnitsLost->units as $unit) {
            $unitMetal = $unit->unitObject->price->resources->metal->get() * $unit->amount;
            $unitCrystal = $unit->unitObject->price->resources->crystal->get() * $unit->amount;
            $unitDeuterium = $unit->unitObject->price->resources->deuterium->get() * $unit->amount;

            $metal += floor($unitMetal * $expeditionDebrisRate);
            $crystal += floor($unitCrystal * $expeditionDebrisRate);

            if ($deuteriumOn) {
                $deuterium += floor($unitDeuterium * $expeditionDebrisRate);
            }
        }

        $expeditionDebris = new Resources($metal, $crystal, $deuterium, 0);

        // Only create debris field if there's actually debris to add
        if ($expeditionDebris->sum() > 0) {
            $debrisFieldService->appendResources($expeditionDebris);
            $debrisFieldService->save();
        }

        // Process battle result: the surviving units plus the fork-original
        // battle rewards (gold trophy vs aliens, captured pirate fleet and
        // resource loot vs pirates, bronze salvage when beaten but surviving).
        [$survivingUnits, $loot] = $this->applyExpeditionBattleRewards($mission, $player, $npcType, $npcFleet, $battleResult);

        // Send battle report message to player
        $this->messageService->sendBattleReportMessageToPlayer($player, $reportId);

        // Send expedition battle outcome message
        if ($npcType === 'pirate') {
            $message_variation_id = ExpeditionBattlePirates::getRandomMessageVariationId();
            $this->messageService->sendSystemMessageToPlayer($player, ExpeditionBattlePirates::class, ['message_variation_id' => $message_variation_id]);
        } else {
            $message_variation_id = ExpeditionBattleAliens::getRandomMessageVariationId();
            $this->messageService->sendSystemMessageToPlayer($player, ExpeditionBattleAliens::class, ['message_variation_id' => $message_variation_id]);
        }

        // CRITICAL: Return surviving units (not added to original)
        return [$survivingUnits, $loot];
    }

    /**
     * Apply the fork-original expedition battle rewards (best-effort, NOT
     * documented upstream) on top of the battle simulation:
     *
     * - Win against aliens: a random Gold-tier shop item as a war trophy.
     * - Win against pirates: capture a random portion (10-50% per ship type)
     *   of the pirate fleet into the returning fleet, plus a random resource
     *   find of up to 100% of the surviving fleet's free cargo capacity.
     * - Lose but keep ships (fleet returns): a random Bronze-tier item
     *   salvaged during the retreat.
     * - Lose and fleet fully destroyed: no reward.
     *
     * @param FleetMission $mission The expedition mission.
     * @param PlayerService $player The mission owner.
     * @param string $npcType 'pirate' or 'alien'.
     * @param UnitCollection $npcFleet The generated enemy fleet (pre-battle).
     * @param BattleResult $battleResult The simulated battle result.
     * @return array{UnitCollection, Resources} [returning units, loot resources]
     */
    private function applyExpeditionBattleRewards(
        FleetMission $mission,
        PlayerService $player,
        string $npcType,
        UnitCollection $npcFleet,
        BattleResult $battleResult,
    ): array {
        $survivingUnits = $battleResult->attackerUnitsResult;
        $loot = new Resources(0, 0, 0, 0);

        $npcSurvivors = $battleResult->defenderUnitsResult->getAmount();
        $playerFleetDestroyed = $survivingUnits->getAmount() === 0;

        if ($npcSurvivors === 0) {
            // The player won the battle.
            if ($npcType === 'alien') {
                // Gold trophy, announced with the battle-trophy message variation.
                $this->grantCatalogItem($player, 'gold', 2);
            } else {
                // Pirates: capture part of their fleet and loot resources.
                $capturedUnits = $this->capturePirateFleet($npcFleet);
                if ($capturedUnits->getAmount() > 0) {
                    $survivingUnits->addCollection($capturedUnits);

                    $messageParams = [];
                    foreach ($capturedUnits->units as $unit) {
                        $messageParams['unit_' . $unit->unitObject->id] = $unit->amount;
                    }
                    $this->messageService->sendSystemMessageToPlayer(
                        $player,
                        ExpeditionGainShips::class,
                        ['message_variation_id' => ExpeditionGainShips::getRandomMessageVariationId()] + $messageParams,
                    );
                }

                $loot = $this->rollPirateResourceLoot($mission, $player, $survivingUnits);
            }
        } elseif (!$playerFleetDestroyed) {
            // Beaten, but the fleet made it back: salvage a Bronze item.
            $this->grantCatalogItem($player, 'bronze', 3);
        }

        return [$survivingUnits, $loot];
    }

    /**
     * Capture a random portion of the defeated pirate fleet: 10-50% per ship
     * type (rounded down). If every type rounds to zero, at least one ship of
     * the most numerous type is captured, so a pirate win always yields spoils.
     *
     * @param UnitCollection $npcFleet The generated pirate fleet.
     * @return UnitCollection The captured ships added to the returning fleet.
     */
    private function capturePirateFleet(UnitCollection $npcFleet): UnitCollection
    {
        $captured = new UnitCollection();

        foreach ($npcFleet->units as $unit) {
            $amount = (int)floor($unit->amount * random_int(10, 50) / 100);
            if ($amount > 0) {
                $captured->addUnit($unit->unitObject, $amount);
            }
        }

        if ($captured->getAmount() === 0 && $npcFleet->getAmount() > 0) {
            $richest = null;
            foreach ($npcFleet->units as $unit) {
                if ($richest === null || $unit->amount > $richest->amount) {
                    $richest = $unit;
                }
            }
            if ($richest !== null) {
                $captured->addUnit($richest->unitObject, 1);
            }
        }

        return $captured;
    }

    /**
     * Roll the pirate resource loot: a random single-resource amount between
     * 0 and 100% of the surviving fleet's free cargo capacity (resources the
     * expedition already carries count against the capacity). Sends the
     * expedition resources message when the loot is above zero.
     *
     * @param FleetMission $mission The expedition mission.
     * @param PlayerService $player The mission owner.
     * @param UnitCollection $survivingUnits The player's returning fleet.
     * @return Resources The loot resources.
     */
    private function rollPirateResourceLoot(FleetMission $mission, PlayerService $player, UnitCollection $survivingUnits): Resources
    {
        $totalCargoCapacity = $survivingUnits->getTotalCargoCapacity($player);

        // Subtract resources already in cargo from the surviving fleet.
        $resourcesInCargo = $mission->metal + $mission->crystal + $mission->deuterium;
        $freeCargoCapacity = max(0, $totalCargoCapacity - (int)$resourcesInCargo);

        // Random resource type (metal/crystal/deuterium) and a random amount
        // up to the full free cargo capacity.
        $resourceTypeInt = random_int(0, 2);
        $resourceType = match ($resourceTypeInt) {
            1 => ResourceType::Crystal,
            2 => ResourceType::Deuterium,
            default => ResourceType::Metal,
        };
        $amount = random_int(0, $freeCargoCapacity);

        $loot = match ($resourceTypeInt) {
            1 => new Resources(0, $amount, 0, 0),
            2 => new Resources(0, 0, $amount, 0),
            default => new Resources($amount, 0, 0, 0),
        };

        if ($loot->sum() > 0) {
            $this->messageService->sendSystemMessageToPlayer($player, ExpeditionGainResources::class, [
                'message_variation_id' => ExpeditionGainResources::getRandomMessageVariationIdForVariant('normal'),
                'resource_type' => $resourceType->value,
                'resource_amount' => $amount,
            ]);
        }

        return $loot;
    }

    /**
     * Grant one shop-catalog item of the given tier: log the movement, then
     * upsert the holding. This is the same grant pattern the auction winner
     * uses; 'loot' is the movement kind tied to free grant sources (deep
     * space finds and expedition battle rewards).
     *
     * @param PlayerService $player The grant recipient.
     * @param string $tier Shop-catalog tier (bronze/silver/gold).
     * @param int $messageVariationId Pinned ExpeditionGainItem variation id:
     *                                1 = peaceful find, 2 = battle trophy,
     *                                3 = battle salvage, 4 = Best Picture
     *                                contest prize (granted by the daily
     *                                award-best-picture-winner draw).
     * @return void
     */
    private function grantCatalogItem(PlayerService $player, string $tier, int $messageVariationId): void
    {
        $pool = array_keys(array_filter(
            AuctionCatalog::items(),
            static fn (array $item): bool => $item['tier'] === $tier,
        ));
        $itemKey = $pool[random_int(0, count($pool) - 1)];
        $itemVersion = 1;

        $holding = ['user_id' => $player->getId(), 'item_key' => $itemKey, 'item_version' => $itemVersion];
        DB::table('item_movements')->insert($holding + ['kind' => 'loot', 'quantity_delta' => 1]);
        DB::table('player_items')->insertOrIgnore($holding + ['quantity' => 0]);
        DB::table('player_items')->where($holding)->increment('quantity');

        // Send a message to the player naming the granted item.
        $this->messageService->sendSystemMessageToPlayer($player, ExpeditionGainItem::class, [
            'message_variation_id' => $messageVariationId,
            'item' => AuctionCatalog::display($itemKey, $itemVersion)['name'],
        ]);
    }

    /**
     * Create a battle report for an expedition battle against pirates or aliens.
     *
     * @param PlayerService $player The player who sent the expedition
     * @param NPCPlayerService $npcPlayer The NPC opponent
     * @param PlanetService $originPlanet The origin planet where expedition launched from
     * @param BattleResult $battleResult The battle result
     * @return int The battle report ID
     */
    private function createExpeditionBattleReport(
        PlayerService $player,
        NPCPlayerService $npcPlayer,
        PlanetService $originPlanet,
        BattleResult $battleResult
    ): int {
        // Create new battle report record
        // Note: Expedition battles are reported at the origin planet, not deep space position 16
        $report = new BattleReport();
        $report->planet_galaxy = $originPlanet->getPlanetCoordinates()->galaxy;
        $report->planet_system = $originPlanet->getPlanetCoordinates()->system;
        $report->planet_position = $originPlanet->getPlanetCoordinates()->position;
        $report->planet_type = $originPlanet->getPlanetType()->value;
        $report->planet_user_id = $player->getId();

        $report->general = [
            'moon_existed' => false,
            'moon_chance' => 0,
            'moon_created' => false,
            'expedition_battle' => true,
            'npc_type' => $npcPlayer->getNpcType(),
        ];

        // SWAP attacker and defender: In expeditions, NPCs attack the player's fleet
        $report->attacker = [
            'player_id' => $npcPlayer->getId(),
            'planet_id' => null, // NPCs don't have planets
            'planet_coords' => $originPlanet->getPlanetCoordinates()->galaxy . ':' .
                               $originPlanet->getPlanetCoordinates()->system . ':16',
            'resource_loss' => $battleResult->defenderResourceLoss->sum(),
            'units' => $battleResult->defenderUnitsStart->toArray(),
            'weapon_technology' => $battleResult->defenderWeaponLevel,
            'shielding_technology' => $battleResult->defenderShieldLevel,
            'armor_technology' => $battleResult->defenderArmorLevel,
        ];

        $report->defender = [
            'player_id' => $player->getId(),
            'resource_loss' => $battleResult->attackerResourceLoss->sum(),
            'units' => $battleResult->attackerUnitsStart->toArray(),
            'weapon_technology' => $battleResult->attackerWeaponLevel,
            'shielding_technology' => $battleResult->attackerShieldLevel,
            'armor_technology' => $battleResult->attackerArmorLevel,
        ];

        $report->loot = [
            'percentage' => 0,
            'metal' => 0,
            'crystal' => 0,
            'deuterium' => 0,
        ];

        $report->debris = [
            'metal' => $battleResult->debris->metal->get(),
            'crystal' => $battleResult->debris->crystal->get(),
            'deuterium' => $battleResult->debris->deuterium->get(),
        ];

        $report->repaired_defenses = [];

        // SWAP round data: NPC is attacker, player is defender
        $rounds = [];
        foreach ($battleResult->rounds as $round) {
            $rounds[] = [
                'attacker_ships' => $round->defenderShips->toArray(),
                'defender_ships' => $round->attackerShips->toArray(),
                'attacker_losses' => $round->defenderLosses->toArray(),
                'defender_losses' => $round->attackerLosses->toArray(),
                'attacker_losses_in_this_round' => $round->defenderLossesInRound->toArray(),
                'defender_losses_in_this_round' => $round->attackerLossesInRound->toArray(),
                'absorbed_damage_attacker' => $round->absorbedDamageDefender,
                'absorbed_damage_defender' => $round->absorbedDamageAttacker,
                'full_strength_attacker' => $round->fullStrengthDefender,
                'full_strength_defender' => $round->fullStrengthAttacker,
                'hits_attacker' => $round->hitsDefender,
                'hits_defender' => $round->hitsAttacker,
            ];
        }

        $report->rounds = $rounds;
        $report->save();

        return $report->id;
    }

    /**
     * Select a random find variant (normal, rare, or exceptional) using weighted probabilities.
     * Normal: 89%, Rare: 10%, Exceptional: 1%.
     *
     * Returns the selected variant name and a corresponding reward multiplier:
     * - normal: 1x
     * - rare: 2–3x (random)
     * - exceptional: 5–10x (random)
     *
     * @return array{variant: string, multiplier: int}
     */
    protected function selectExpeditionFindVariant(): array
    {
        $selectedVariant = AppUtil::selectWeightedRandom(['normal' => 89, 'rare' => 10, 'exceptional' => 1]);

        $multiplier = match($selectedVariant) {
            'rare' => random_int(2, 3),
            'exceptional' => random_int(5, 10),
            default => 1,
        };

        return ['variant' => (string)$selectedVariant, 'multiplier' => $multiplier];
    }

    /**
     * Select a random expedition outcome based on configured weights. Higher weight
     * for a particular outcome means more chance of that outcome being selected
     * relative to the other outcomes.
     *
     * @param FleetMission $mission The fleet mission to select an outcome for
     * @return ExpeditionOutcomeType
     */
    private function selectRandomOutcome(FleetMission $mission): ExpeditionOutcomeType
    {
        // Map outcome types to their weights
        $outcomeMapping = [
            'dark_matter' => ExpeditionOutcomeType::GainDarkMatter,
            'ships' => ExpeditionOutcomeType::GainShips,
            'resources' => ExpeditionOutcomeType::GainResources,
            'delay' => ExpeditionOutcomeType::FailedAndDelay,
            'speedup' => ExpeditionOutcomeType::FailedAndSpeedup,
            'nothing' => ExpeditionOutcomeType::Failed,
            'black_hole' => ExpeditionOutcomeType::LossOfFleet,
            'pirates' => ExpeditionOutcomeType::BattlePirates,
            'aliens' => ExpeditionOutcomeType::BattleAliens,
            'merchant' => ExpeditionOutcomeType::GainMerchantTrade,
            'items' => ExpeditionOutcomeType::GainItems,
        ];

        $weights = $this->getOutcomeWeights($mission);

        // Combat encounter gate (fork-original): the configured encounter chance
        // decides WHETHER an expedition runs into pirates or aliens; the
        // pirates/aliens weights only split the encounter between the two.
        // Every class rolls the full gate — the former Discoverer halving was
        // removed in the 2026-12-22 combat-gate rebalance.
        $piratesWeight = (float)($weights['pirates'] ?? 0);
        $aliensWeight = (float)($weights['aliens'] ?? 0);
        if ($piratesWeight > 0 || $aliensWeight > 0) {
            // Sum of the peaceful outcome weights: when no peaceful outcome
            // is enabled, a combat encounter is guaranteed (this keeps
            // battle-only configurations deterministic).
            $peacefulWeight = 0.0;
            foreach ($weights as $key => $weight) {
                if ($key === 'pirates' || $key === 'aliens' || !isset($outcomeMapping[$key])) {
                    continue;
                }
                if ($weight > 0) {
                    $peacefulWeight += $weight;
                }
            }

            if ($peacefulWeight <= 0) {
                return $this->selectEnemyType($piratesWeight, $aliensWeight);
            }

            $player = $this->playerServiceFactory->make($mission->user_id, true);
            $characterClassService = app(CharacterClassService::class);
            $classMultiplier = $characterClassService->getExpeditionEnemyChanceMultiplier($player->getUser());
            $encounterChance = $this->settings->expeditionCombatEncounterChance() * $classMultiplier;

            // Ten-thousandths of a percent for integer rolls (20% -> 2000 of 10000).
            $rollThreshold = (int)round($encounterChance * 100);
            if ($rollThreshold > 0 && random_int(1, 10000) <= $rollThreshold) {
                return $this->selectEnemyType($piratesWeight, $aliensWeight);
            }
        }

        // Build weighted array of enabled non-combat outcomes (pirates/aliens
        // are handled exclusively by the encounter gate above).
        $weightedOutcomes = [];
        $totalWeight = 0;

        foreach ($weights as $key => $weight) {
            if ($key === 'pirates' || $key === 'aliens') {
                continue;
            }
            if (!isset($outcomeMapping[$key])) {
                continue;
            }

            $outcome = $outcomeMapping[$key];

            // Skip outcomes with 0 weight (disabled)
            if ($weight <= 0) {
                continue;
            }

            $weightedOutcomes[] = [
                'outcome' => $outcome,
                'weight' => $weight,
            ];
            $totalWeight += $weight;
        }

        // If no outcomes have weight > 0, default to failure
        if (empty($weightedOutcomes) || $totalWeight <= 0) {
            return ExpeditionOutcomeType::Failed;
        }

        // Scale weights to integers (multiply by 10) to avoid precision loss
        // from casting float totals to int for random_int(). Without this,
        // outcomes with small fractional weights (e.g. merchant 0.4, black_hole 0.2)
        // can fall into sub-integer gaps in the cumulative range and become unreachable.
        $scaledTotal = (int)round($totalWeight * 10);
        $random = random_int(1, $scaledTotal);

        // Find which outcome was selected
        $currentWeight = 0;
        foreach ($weightedOutcomes as $weighted) {
            $currentWeight += (int)round($weighted['weight'] * 10);
            if ($random <= $currentWeight) {
                return $weighted['outcome'];
            }
        }

        // Fallback (should never reach here)
        return ExpeditionOutcomeType::Failed;
    }

    /**
     * Split a combat encounter between pirates and aliens by their relative
     * weights (e.g. 3.0 vs 1.5 = 2:1 pirates:aliens). Fork-original: the
     * weights no longer control HOW OFTEN combat happens (that is the
     * encounter gate), only WHICH enemy is met.
     *
     * @param float $piratesWeight Weight of the pirate encounter.
     * @param float $aliensWeight Weight of the alien encounter.
     * @return ExpeditionOutcomeType BattlePirates or BattleAliens.
     */
    private function selectEnemyType(float $piratesWeight, float $aliensWeight): ExpeditionOutcomeType
    {
        if ($aliensWeight <= 0) {
            return ExpeditionOutcomeType::BattlePirates;
        }
        if ($piratesWeight <= 0) {
            return ExpeditionOutcomeType::BattleAliens;
        }

        $piratesScaled = (int)round($piratesWeight * 1000);
        $aliensScaled = (int)round($aliensWeight * 1000);
        if (random_int(1, $piratesScaled + $aliensScaled) <= $piratesScaled) {
            return ExpeditionOutcomeType::BattlePirates;
        }

        return ExpeditionOutcomeType::BattleAliens;
    }

    /**
     * Get the base max find amount based on the rank 1 highscore points.
     * Returns a random value between 10% and 100% of the max for variance.
     *
     * @return int
     */
    protected function getBaseMaxFindFromHighscore(): int
    {
        // Max resources found is according to these params:
        // Number 1 player highscore "general" points determines the max resources found:
        // < 10.000 points: 40.000 metal
        // < 100.000 points: 500.000 metal
        // < 1.000.000 points: 1.200.000 metal
        // < 5.000.000 points: 1.800.000 metal
        // < 25.000.000 points: 2.400.000 metal
        // < 50.000.000 points: 3.000.000 metal
        // < 75.000.000 points: 3.600.000 metal
        // < 100.000.000 points: 4.200.000 metal
        // > 100.000.000 points: 5.000.000 metal
        $rank_1_highscore = Highscore::orderByDesc(HighscoreTypeEnum::general->name)->first();
        $rank_1_highscore_points = $rank_1_highscore === null ? 0 : $rank_1_highscore->general;

        if ($rank_1_highscore_points < 10000) {
            $max = 40000;
        } elseif ($rank_1_highscore_points < 100000) {
            $max = 500000;
        } elseif ($rank_1_highscore_points < 1000000) {
            $max = 1200000;
        } elseif ($rank_1_highscore_points < 5000000) {
            $max = 1800000;
        } elseif ($rank_1_highscore_points < 25000000) {
            $max = 2400000;
        } elseif ($rank_1_highscore_points < 50000000) {
            $max = 3000000;
        } elseif ($rank_1_highscore_points < 75000000) {
            $max = 3600000;
        } elseif ($rank_1_highscore_points < 100000000) {
            $max = 4200000;
        } else {
            $max = 5000000;
        }

        // Set min to at least 10% of the max.
        $min = max(1, (int)floor($max * 0.1));

        // Pick a random amount between min and max.
        return random_int($min, $max);
    }

    /**
     * Get the max resource find based on the rank 1 highscore points.
     *
     * @param FleetMission $mission
     * @return int
     */
    private function determineMaxResourceFind(FleetMission $mission): int
    {
        $resourceAmount = $this->getBaseMaxFindFromHighscore();

        // Apply Discoverer class expedition resource multiplier (economy speed * 1.5 for Discoverer, 1.0 for others)
        // Crystal is 2/3 of the metal find.
        // Deuterium is 1/3 of the metal find.
        $player = $this->playerServiceFactory->make($mission->user_id, true);
        $characterClassService = app(CharacterClassService::class);
        $economySpeed = $this->settings->economySpeed();
        $expeditionMultiplier = $characterClassService->getExpeditionResourceMultiplier($player->getUser(), $economySpeed);
        $resourceAmount = (int)($resourceAmount * $expeditionMultiplier);

        // If the fleet contains a Pathfinder, double the max resource find
        $fleetUnits = $this->fleetMissionService->getFleetUnits(mission: $mission);
        $objectService = app(ObjectService::class);
        try {
            $hasPathfinder = $fleetUnits->hasUnit($objectService->getShipObjectByMachineName('pathfinder'));
            if ($hasPathfinder) {
                $resourceAmount = $resourceAmount * 2;
            }
        } catch (Exception $e) {
            // Pathfinder not found in object service, skip bonus
        }

        // Apply resource rewards multiplier
        $settingsService = app(SettingsService::class);
        $resourceMultiplier = $settingsService->expeditionRewardMultiplierResources();
        $resourceAmount = $resourceAmount * $resourceMultiplier;

        // SpaceShelf balance tweak: astrophysics research boosts resource finds
        // by 10% of the base amount per research level.
        $astroMultiplier = 1 + (0.1 * $player->getResearchLevel('astrophysics'));
        $resourceAmount = $resourceAmount * $astroMultiplier;

        return (int)$resourceAmount;
    }

    /**
     * Get the max ship find based on the rank 1 highscore points.
     *
     * @param FleetMission $mission
     * @return int
     */
    private function determineMaxShipFind(FleetMission $mission): int
    {
        $resourceAmount = $this->getBaseMaxFindFromHighscore();

        // Apply Discoverer class expedition resource multiplier (economy speed * 1.5 for Discoverer, 1.0 for others)
        $player = $this->playerServiceFactory->make($mission->user_id, true);
        $characterClassService = app(CharacterClassService::class);
        $economySpeed = $this->settings->economySpeed();
        $expeditionMultiplier = $characterClassService->getExpeditionResourceMultiplier($player->getUser(), $economySpeed);
        $resourceAmount = (int)($resourceAmount * $expeditionMultiplier);

        // If the fleet contains a Pathfinder, double the max ship find
        $fleetUnits = $this->fleetMissionService->getFleetUnits(mission: $mission);
        $objectService = app(ObjectService::class);
        try {
            $hasPathfinder = $fleetUnits->hasUnit($objectService->getShipObjectByMachineName('pathfinder'));
            if ($hasPathfinder) {
                $resourceAmount = $resourceAmount * 2;
            }
        } catch (Exception $e) {
            // Pathfinder not found in object service, skip bonus
        }

        // Apply ship rewards multiplier
        $settingsService = app(SettingsService::class);
        $shipMultiplier = $settingsService->expeditionRewardMultiplierShips();
        $resourceAmount = $resourceAmount * $shipMultiplier;

        // SpaceShelf balance tweak: astrophysics research boosts ship finds
        // by 10% of the base amount per research level.
        $astroMultiplier = 1 + (0.1 * $player->getResearchLevel('astrophysics'));
        $resourceAmount = $resourceAmount * $astroMultiplier;

        return (int)$resourceAmount;
    }

    /**
     * Fork-original expedition rule (best-effort, NOT documented upstream): every hour the
     * fleet stays in deep space beyond the mandatory first grows resource and ship finds by
     * expedition_duration_bonus_per_hour (default +10% per extra hour). Vanilla rolls one
     * find regardless of duration and never scales its size with it; this fork makes longer
     * holds pay for their extra hold fuel and bigger delay exposure. Dark Matter, merchant
     * and battle outcomes stay duration-independent.
     *
     * @param FleetMission $mission
     * @return float
     */
    private function expeditionDurationMultiplier(FleetMission $mission): float
    {
        $perHourBonus = max(0.0, $this->settings->expeditionDurationBonusPerHour());
        $holdingHours = (int)round(($mission->time_holding ?? 0) / 3600);

        return 1.0 + max(0, $holdingHours - 1) * $perHourBonus;
    }
}
