<?php

namespace OGame\GameMissions;

use Exception;
use OGame\Enums\FleetMissionStatus;
use OGame\Enums\FleetSpeedType;
use OGame\GameMessages\DebrisFieldHarvest;
use OGame\GameMessages\FleetLostContact;
use OGame\GameMessages\WarDeclared;
use OGame\GameMissions\Abstracts\GameMission;
use OGame\GameMissions\BattleEngine\Models\AttackerFleetResult;
use OGame\GameMissions\BattleEngine\Models\BattleResult;
use OGame\GameMissions\BattleEngine\PhpBattleEngine;
use OGame\GameMissions\BattleEngine\RustBattleEngine;
use OGame\GameMissions\BattleEngine\Services\LootService;
use OGame\GameMissions\Models\MissionPossibleStatus;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\BattleReport;
use OGame\Models\Enums\PlanetType;
use OGame\Models\FleetMission;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Services\CharacterClassService;
use OGame\Services\ChatService;
use OGame\Services\CombatIntelService;
use OGame\Services\CombatStatsService;
use OGame\Services\DebrisFieldService;
use OGame\Services\DiplomacyService;
use OGame\Services\ObjectService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use OGame\Services\WreckFieldService;
use RuntimeException;
use Throwable;

class AttackMission extends GameMission
{
    protected static string $name = 'Attack';
    protected static int $typeId = 1;
    protected static bool $hasReturnMission = true;
    protected static bool $blockedByServerAttackBlock = true;
    protected static FleetSpeedType $fleetSpeedType = FleetSpeedType::war;
    protected static FleetMissionStatus $friendlyStatus = FleetMissionStatus::Hostile;

    /**
     * @inheritdoc
     */
    public function isMissionPossible(PlanetService $planet, Coordinate $targetCoordinate, PlanetType $targetType, UnitCollection $units): MissionPossibleStatus
    {
        $parentCheck = parent::isMissionPossible($planet, $targetCoordinate, $targetType, $units);
        if (!$parentCheck->possible) {
            return $parentCheck;
        }

        // Attack mission is only possible for planets and moons.
        if (!in_array($targetType, [PlanetType::Planet, PlanetType::Moon])) {
            return new MissionPossibleStatus(false);
        }

        // If target planet does not exist, the mission is not possible.
        $targetPlanet = $this->planetServiceFactory->makeForCoordinate($targetCoordinate, true, $targetType);
        if ($targetPlanet === null) {
            return new MissionPossibleStatus(false);
        }

        // Destroyed moons cannot be attacked; destroyed planets can.
        if ($destroyedCheck = $this->checkDestroyedTarget($targetPlanet, $targetType, true)) {
            return $destroyedCheck;
        }

        // If planet belongs to current player, the mission is not possible.
        if ($ownPlanetCheck = $this->checkOwnPlanet($planet, $targetPlanet)) {
            return $ownPlanetCheck;
        }

        // If target player is in vacation mode, the mission is not possible.
        if ($vacationCheck = $this->checkTargetVacationMode($targetPlanet)) {
            return $vacationCheck;
        }

        // Planets belonging to administrator accounts cannot be attacked.
        if ($adminCheck = $this->checkAdminProtection($targetPlanet, __('This planet belongs to an administrator and cannot be attacked.'))) {
            return $adminCheck;
        }

        // Players cannot attack members of their own alliance.
        if ($allyCheck = $this->checkSameAllianceTarget($planet, $targetPlanet, __('You cannot attack players in your alliance!'))) {
            return $allyCheck;
        }

        // If all checks pass, the mission is possible.
        return new MissionPossibleStatus(true);
    }

    /**
     * @inheritdoc
     * @throws Throwable
     */
    protected function processArrival(FleetMission $mission): void
    {
        // In a union, only the initiator (slot 1) should execute the battle.
        // Non-initiator missions are collected by collectAttackingFleets() and their
        // return missions are handled by the multi-attacker processing block.
        if ($mission->isInUnion() && $mission->union_slot !== 1) {
            return;
        }

        if ($mission->planet_id_to === null) {
            throw new RuntimeException('Attack mission has no target planet.');
        }
        $defenderPlanet = $this->planetServiceFactory->make($mission->planet_id_to, true);
        if ($defenderPlanet === null) {
            throw new RuntimeException('Attack mission target planet does not exist.');
        }
        $defenderPlayer = $defenderPlanet->getPlayer();
        if ($defenderPlayer === null) {
            throw new RuntimeException('Attack mission target planet has no owner.');
        }

        // Trigger defender planet update to make sure the battle uses up-to-date info.
        $defenderPlanet->update();

        // Collect all attacking fleets (single or union)
        $attackerFleets = $this->collectAttackingFleets($mission);

        // Get the initiator (first fleet) for things like origin planet
        $initiatorFleet = $attackerFleets[0];
        $attackerPlayer = $initiatorFleet->player;

        // Collect all defending fleets (planet owner + ACS defend fleets)
        $defenders = $this->collectDefendingFleets($defenderPlanet);

        // Execute the battle logic using configured battle engine
        switch ($this->settings->battleEngine()) {
            case 'php':
                $battleEngine = new PhpBattleEngine($attackerFleets, $defenderPlanet, $defenders, $this->settings);
                break;
            case 'rust':
            default:
                // Default to RustBattleEngine if no specific engine is configured
                $battleEngine = new RustBattleEngine($attackerFleets, $defenderPlanet, $defenders, $this->settings);
                break;
        }

        $battleEngine->setRetreatAfterDefenderRetreat((bool)$mission->retreat_after_defender_retreat);
        $battleResult = $battleEngine->simulateBattle();

        // Set the attacker's origin planet ID on the battle result for the battle report.
        if ($mission->planet_id_from === null) {
            throw new RuntimeException('Attack mission has no origin planet.');
        }
        $battleResult->attackerPlanetId = $mission->planet_id_from;

        // Record cumulative combat statistics for the military highscore
        // sub-categories (built/destroyed/lost/honor) for every participant.
        $combatStatsService = resolve(CombatStatsService::class);
        $combatStatsService->recordBattle(
            $battleResult,
            array_map(fn ($fleetResult) => $fleetResult->playerId, $battleResult->attackerFleetResults) ?: [$attackerPlayer->getId()],
            array_merge(
                [$defenderPlanet->getPlayer()?->getId()],
                array_map(fn ($fleetResult) => $fleetResult->ownerId, $battleResult->defenderFleetResults),
            ),
        );

        // Deduct loot from the target planet.
        $defenderPlanet->deductResources($battleResult->loot);

        // Process defender fleet results (planet owner + ACS defend fleets)
        foreach ($battleResult->defenderFleetResults as $fleetResult) {
            if ($fleetResult->fleetMissionId === 0) {
                // Planet owner's stationary forces - remove permanently lost units
                // Calculate permanently lost: lost units minus repaired defenses
                $permanentlyLostUnits = clone $fleetResult->unitsLost;

                // Safely subtract repaired defenses - only subtract units that actually exist in the lost units
                if ($battleResult->repairedDefenses->getAmount() > 0) {
                    foreach ($battleResult->repairedDefenses->units as $repairedUnit) {
                        // Only subtract if this unit type exists in our lost units
                        if ($permanentlyLostUnits->hasUnit($repairedUnit->unitObject)) {
                            $permanentlyLostUnits->removeUnit($repairedUnit->unitObject, $repairedUnit->amount, true);
                        }
                    }
                }

                // Only remove units if there are any to remove
                if ($permanentlyLostUnits->getAmount() > 0) {
                    $defenderPlanet->removeUnits($permanentlyLostUnits, false);
                }

                $defenderPlanet->save();
            } else {
                // ACS Defend fleet - handle return or destruction
                $defendMission = FleetMission::find($fleetResult->fleetMissionId);
                if ($defendMission) {
                    if ($fleetResult->completelyDestroyed) {
                        // Fleet was completely destroyed - no return mission
                        $defendMission->processed = 1;
                        $defendMission->save();

                        // Send fleet lost contact message to the fleet owner
                        $fleetOwner = $this->playerServiceFactory->make($fleetResult->ownerId);
                        $coordinates = '[coordinates]' . $defenderPlanet->getPlanetCoordinates()->asString() . '[/coordinates]';
                        $this->messageService->sendSystemMessageToPlayer($fleetOwner, FleetLostContact::class, [
                            'coordinates' => $coordinates,
                        ]);
                    } else {
                        // Fleet survived - update the outbound ACS defend mission with the
                        // post-battle unit counts and proportional resources. The fleet continues
                        // to hold at the target planet until its hold time expires, at which point
                        // AcsDefendMission::processArrival() creates the single return mission.
                        //
                        // We deliberately do NOT call startReturn() here because doing so would:
                        // 1. Show a second fleet slot in the widget immediately after battle.
                        // 2. Leave a dangling return mission if the player later recalls the fleet,
                        //    causing both missions to process and double the ships returned.
                        $fleetOwner = $this->playerServiceFactory->make($fleetResult->ownerId);
                        $originalUnits = $this->fleetMissionService->getFleetUnits($defendMission);
                        $originalCargoCapacity = $originalUnits->getTotalCargoCapacity($fleetOwner);
                        $remainingCargoCapacity = $fleetResult->unitsResult->getTotalCargoCapacity($fleetOwner);

                        $survivalRate = $originalCargoCapacity > 0
                            ? $remainingCargoCapacity / $originalCargoCapacity
                            : 0;

                        // Zero out all ship columns first (covers ship types fully destroyed in battle)
                        foreach ($originalUnits->units as $unit) {
                            $defendMission->{$unit->unitObject->machine_name} = 0;
                        }

                        // Set surviving ship counts
                        foreach ($fleetResult->unitsResult->units as $unit) {
                            $defendMission->{$unit->unitObject->machine_name} = $unit->amount;
                        }

                        // Update resources to the proportionally surviving amounts
                        $defendMission->metal = max(0, (int)($defendMission->metal * $survivalRate));
                        $defendMission->crystal = max(0, (int)($defendMission->crystal * $survivalRate));
                        $defendMission->deuterium = max(0, (int)($defendMission->deuterium * $survivalRate));

                        $defendMission->save();
                    }
                }
            }
        }

        // Process attacker fleet results (handle multi-fleet ACS battles)
        // Only use this loop for multi-attacker battles (count > 1)
        // Single-attacker battles use the original logic below
        if (count($battleResult->attackerFleetResults) > 1) {
            // Multi-attacker battle - process each fleet separately
            foreach ($battleResult->attackerFleetResults as $fleetResult) {
                $fleetMission = FleetMission::find($fleetResult->fleetMissionId);
                if (!$fleetMission || $fleetMission->canceled) {
                    continue; // Fleet may have been recalled or deleted
                }

                if ($fleetResult->completelyDestroyed || !$fleetResult->hasSurvivors()) {
                    // Fleet completely destroyed - no return mission
                    $fleetMission->processed = 1;
                    $fleetMission->save();

                    // Send fleet lost contact message to the fleet owner
                    $fleetOwner = $this->playerServiceFactory->make($fleetResult->playerId);
                    $coordinates = '[coordinates]' . $defenderPlanet->getPlanetCoordinates()->asString() . '[/coordinates]';
                    $this->messageService->sendSystemMessageToPlayer($fleetOwner, FleetLostContact::class, [
                        'coordinates' => $coordinates,
                    ]);
                } else {
                    // Fleet survived - create return mission with survivors
                    $fleetOwner = $this->playerServiceFactory->make($fleetResult->playerId);

                    // Return resources: carried cargo + loot share + Reaper debris share.
                    // The free-cargo cap below keeps the total within survivor capacity.
                    $totalResources = new Resources(
                        $fleetResult->survivingCargo->metal->get() + $fleetResult->lootShare->metal->get() + $fleetResult->debrisShare->metal->get(),
                        $fleetResult->survivingCargo->crystal->get() + $fleetResult->lootShare->crystal->get() + $fleetResult->debrisShare->crystal->get(),
                        $fleetResult->survivingCargo->deuterium->get() + $fleetResult->lootShare->deuterium->get() + $fleetResult->debrisShare->deuterium->get(),
                        0
                    );

                    // Ensure total doesn't exceed surviving cargo capacity
                    $remainingCargoCapacity = $fleetResult->unitsResult->getTotalCargoCapacity($fleetOwner);
                    if ($totalResources->sum() > $remainingCargoCapacity) {
                        $totalResources = LootService::distributeLoot($totalResources, $remainingCargoCapacity);
                    }

                    // Calculate natural return duration based on surviving ships and owner's tech.
                    // In original OGame, post-battle returns use each fleet's own natural speed,
                    // not the synced union speed. The origin planet provides correct tech levels
                    // for speed calculation, and distance is symmetric.
                    if ($fleetMission->planet_id_from === null) {
                        throw new RuntimeException('Attacking fleet mission has no origin planet.');
                    }
                    $originPlanet = $this->planetServiceFactory->makeForPlayer(
                        $fleetOwner,
                        $fleetMission->planet_id_from
                    );
                    $naturalReturnDuration = $this->fleetMissionService->calculateFleetMissionDuration(
                        $originPlanet,
                        $defenderPlanet->getPlanetCoordinates(),
                        $fleetResult->unitsResult,
                        $this,
                        10,
                        $defenderPlanet->getPlanetType(),
                        $fleetMission->speed_snapshot
                    );

                    // Calculate wreck field for General class attacker
                    // General perk: wreck field from attacker's lost ships is transported back with the return mission
                    $attackerWreckFieldData = null;
                    $characterClassService = resolve(CharacterClassService::class);
                    if ($characterClassService->isGeneral($fleetOwner->getUser())) {
                        $attackerWreckFieldData = $this->calculateAttackerWreckField($fleetResult->unitsLost, $fleetResult->unitsStart, $originPlanet);
                    }

                    // Mark outbound mission as processed and create return mission with survivors
                    $fleetMission->processed = 1;
                    $fleetMission->save();
                    $this->startReturn($fleetMission, $totalResources, $fleetResult->unitsResult, 0, $attackerWreckFieldData, $naturalReturnDuration);
                }
            }
        }

        // Create or append debris field.
        // TODO: we could change this debris field append logic to do everything in a single query to
        // prevent race conditions. Check this later when looking into reducing chance of race conditions occurring.
        $debrisFieldService = resolve(DebrisFieldService::class);
        $debrisFieldService->loadOrCreateForCoordinates($defenderPlanet->getPlanetCoordinates());

        // Check if attacker has Reaper ships for automatic debris collection (General class only)
        $attackerCollectedDebris = new Resources(0, 0, 0, 0);
        $defenderCollectedDebris = new Resources(0, 0, 0, 0);
        $characterClassService = app(CharacterClassService::class);

        // Attacker Reaper collection. Every surviving Reaper collects debris up to its
        // owner's cargo capacity; in ACS battles the collected pool is split between the
        // attacking fleets by surviving Reaper capacity share.
        $attackerDebrisCollectionPercentage = $characterClassService->getReaperDebrisCollectionPercentage($attackerPlayer->getUser());
        if ($attackerDebrisCollectionPercentage > 0) {
            $reaperObject = ObjectService::getShipObjectByMachineName('reaper');

            // Per-fleet surviving Reaper cargo capacity, keyed by fleet mission ID.
            $fleetReaperCapacity = [];
            $totalReaperCapacity = 0;
            foreach ($battleResult->attackerFleetResults as $fleetResult) {
                $fleetReaperCount = $fleetResult->unitsResult->getAmountByMachineName('reaper');
                if ($fleetReaperCount <= 0) {
                    continue;
                }
                $fleetOwner = $this->playerServiceFactory->make($fleetResult->playerId);
                $capacity = (int)($reaperObject->properties->capacity->calculate($fleetOwner)->totalValue * $fleetReaperCount);
                if ($capacity <= 0) {
                    continue;
                }
                $fleetReaperCapacity[$fleetResult->fleetMissionId] = $capacity;
                $totalReaperCapacity += $capacity;
            }

            if ($totalReaperCapacity > 0) {
                // Calculate 30% of the debris to be collected automatically
                $collectionAmount = new Resources(
                    (int)($battleResult->debris->metal->get() * $attackerDebrisCollectionPercentage),
                    (int)($battleResult->debris->crystal->get() * $attackerDebrisCollectionPercentage),
                    (int)($battleResult->debris->deuterium->get() * $attackerDebrisCollectionPercentage),
                    0
                );

                // Limit collected debris to Reaper cargo capacity
                // (Can collect maximum 30% of debris OR Reaper capacity, whichever is lower)
                if ($collectionAmount->sum() <= $totalReaperCapacity) {
                    $attackerCollectedDebris = $collectionAmount;
                } else {
                    // Distribute the 30% debris amount across Reaper capacity
                    $attackerCollectedDebris = LootService::distributeLoot($collectionAmount, $totalReaperCapacity);
                }

                // Loot and carried resources already occupy part of the surviving fleets'
                // cargo space. Cap automatic Reaper collection to the remaining free space
                // so excess debris stays in the debris field instead of disappearing.
                $availableForCollectedDebris = 0;
                foreach ($battleResult->attackerFleetResults as $fleetResult) {
                    if ($fleetResult->completelyDestroyed || !$fleetResult->hasSurvivors()) {
                        continue;
                    }
                    $fleetOwner = $this->playerServiceFactory->make($fleetResult->playerId);
                    $remainingCargoCapacity = $fleetResult->unitsResult->getTotalCargoCapacity($fleetOwner);
                    $availableForCollectedDebris += max(
                        0,
                        (int)($remainingCargoCapacity - $fleetResult->survivingCargo->sum() - $fleetResult->lootShare->sum())
                    );
                }

                if ($attackerCollectedDebris->sum() > $availableForCollectedDebris) {
                    $attackerCollectedDebris = LootService::distributeLoot($attackerCollectedDebris, $availableForCollectedDebris);
                }

                // Split the collected debris between the fleets by Reaper capacity share.
                $this->distributeDebrisByCapacity(
                    $battleResult->attackerFleetResults,
                    $fleetReaperCapacity,
                    $totalReaperCapacity,
                    $attackerCollectedDebris
                );
            }
        }

        // Calculate remaining debris after attacker collection
        $debrisAfterAttackerCollection = new Resources(
            $battleResult->debris->metal->get() - $attackerCollectedDebris->metal->get(),
            $battleResult->debris->crystal->get() - $attackerCollectedDebris->crystal->get(),
            $battleResult->debris->deuterium->get() - $attackerCollectedDebris->deuterium->get(),
            0
        );

        // Defender Reaper collection (from remaining debris after attacker collection)
        $defenderDebrisCollectionPercentage = $characterClassService->getReaperDebrisCollectionPercentage($defenderPlayer->getUser());
        if ($defenderDebrisCollectionPercentage > 0 && $battleResult->defenderUnitsResult->getAmountByMachineName('reaper') > 0) {
            // Calculate 30% of the remaining debris
            $collectionAmount = new Resources(
                (int)($debrisAfterAttackerCollection->metal->get() * $defenderDebrisCollectionPercentage),
                (int)($debrisAfterAttackerCollection->crystal->get() * $defenderDebrisCollectionPercentage),
                (int)($debrisAfterAttackerCollection->deuterium->get() * $defenderDebrisCollectionPercentage),
                0
            );

            // Calculate defender Reaper cargo capacity
            $reaperObject = ObjectService::getShipObjectByMachineName('reaper');
            $defenderReaperCount = $battleResult->defenderUnitsResult->getAmountByMachineName('reaper');
            $defenderReaperCargoCapacity = $reaperObject->properties->capacity->calculate($defenderPlayer)->totalValue * $defenderReaperCount;

            // Limit collected debris to Reaper cargo capacity
            if ($collectionAmount->sum() <= $defenderReaperCargoCapacity) {
                $defenderCollectedDebris = $collectionAmount;
            } else {
                // Distribute the 30% debris amount across Reaper capacity
                $defenderCollectedDebris = LootService::distributeLoot($collectionAmount, $defenderReaperCargoCapacity);
            }

            // Add collected debris to defender planet's resources
            $defenderPlanet->addResources($defenderCollectedDebris);
            $defenderPlanet->save();
        }

        // Total collected debris for battle report
        $collectedDebris = new Resources(
            $attackerCollectedDebris->metal->get() + $defenderCollectedDebris->metal->get(),
            $attackerCollectedDebris->crystal->get() + $defenderCollectedDebris->crystal->get(),
            $attackerCollectedDebris->deuterium->get() + $defenderCollectedDebris->deuterium->get(),
            0
        );

        // Add debris to the field (minus what was collected by both attacker and defender Reapers)
        $remainingDebris = new Resources(
            $debrisAfterAttackerCollection->metal->get() - $defenderCollectedDebris->metal->get(),
            $debrisAfterAttackerCollection->crystal->get() - $defenderCollectedDebris->crystal->get(),
            $debrisAfterAttackerCollection->deuterium->get() - $defenderCollectedDebris->deuterium->get(),
            0
        );
        $debrisFieldService->appendResources($remainingDebris);

        // Save the debris field
        $debrisFieldService->save();

        // Create or extend wreck field at defender's location if conditions are met
        // Note: If attacker is General class, a separate wreck field will be created at the attacker's
        // origin planet when the return mission arrives (see processReturn method).
        // IMPORTANT: If the battle is on a moon, the wreck field is created at the planet's coordinates
        // (not the moon's), and can only be interacted with from the planet.
        if (!empty($battleResult->wreckField) && $battleResult->wreckField['formed']) {
            $wreckFieldService = new WreckFieldService($defenderPlayer, $this->settings);

            // Determine the coordinates for the wreck field
            // If battle is on a moon, use the planet's coordinates. If on a planet, use its own coordinates.
            $wreckFieldCoordinates = $defenderPlanet->isMoon()
                ? $defenderPlanet->planet()->getPlanetCoordinates()
                : $defenderPlanet->getPlanetCoordinates();

            $wreckField = $wreckFieldService->createWreckField(
                $wreckFieldCoordinates,
                $battleResult->wreckField['ships'],
                $defenderPlayer->getId()
            );
        }

        // Create a moon for defender if result of battle indicates so and defender planet does not already have a moon.
        // Only create moon if defender is a planet (not already a moon).
        if ($defenderPlanet->isPlanet() && !$defenderPlanet->hasMoon() && $battleResult->moonCreated) {
            $debrisAmount = (int)$battleResult->debris->sum();
            $this->planetServiceFactory->createMoonForPlanet($defenderPlanet, $debrisAmount, $battleResult->moonChance);

            // Shout the moon birth into the public universe chat (fork-original).
            resolve(ChatService::class)->announceMoonCreation(
                $defenderPlanet->getPlanetCoordinates()->asString(),
                $battleResult->moonChance
            );
        }

        // Check if attacker fleet was destroyed in first round
        $attackerDestroyedFirstRound = false;
        if (count($battleResult->rounds) > 0) {
            $firstRound = $battleResult->rounds[0];
            if ($firstRound->attackerShips->getAmount() === 0) {
                $attackerDestroyedFirstRound = true;
            }
        }

        $isMultiAttackerBattle = count($battleResult->attackerFleetResults) > 1;

        if ($attackerDestroyedFirstRound) {
            // Single attacker: send simplified "fleet lost contact" message here (no fleet
            // or tech info). Multi-attacker ACS battles already sent one per destroyed fleet
            // in the attacker results loop above.
            if (!$isMultiAttackerBattle) {
                $coordinates = '[coordinates]' . $defenderPlanet->getPlanetCoordinates()->asString() . '[/coordinates]';
                $this->messageService->sendSystemMessageToPlayer($attackerPlayer, FleetLostContact::class, [
                    'coordinates' => $coordinates,
                ]);
            }

            // Send full battle report to defender
            $reportId = $this->createBattleReport($attackerPlayer, $defenderPlanet, $battleResult, $collectedDebris, $attackerCollectedDebris, $defenderCollectedDebris);
            $this->messageService->sendBattleReportMessageToPlayer($defenderPlayer, $reportId);
        } else {
            // Normal behavior: send battle report to all attackers and the defender.
            $reportId = $this->createBattleReport($attackerPlayer, $defenderPlanet, $battleResult, $collectedDebris, $attackerCollectedDebris, $defenderCollectedDebris);

            // Vanilla OGame ACS: every union member that dispatched a fleet to the battle
            // receives the same combined combat report, not just the initiator.
            $notifiedPlayerIds = [];
            foreach ($battleResult->attackerFleetResults as $fleetResult) {
                if (isset($notifiedPlayerIds[$fleetResult->playerId])) {
                    continue; // Same player can only appear once per union, but be defensive.
                }
                $notifiedPlayerIds[$fleetResult->playerId] = true;
                $this->messageService->sendBattleReportMessageToPlayer(
                    $this->playerServiceFactory->make($fleetResult->playerId),
                    $reportId
                );
            }

            // Send to defender.
            $this->messageService->sendBattleReportMessageToPlayer($defenderPlayer, $reportId);
        }

        // Combat-derived intel (fork-original, best-effort, NOT documented
        // upstream): every participant reads the force it faced in the battle
        // report; bots fold that into their own espionage history so the next
        // decision fights an honest picture instead of attacking blind.
        resolve(CombatIntelService::class)->learnFromBattle($reportId);

        // Fork-original diplomacy: the victim may declare war on the attacker
        // after the battle resolves (best-effort design, NOT upstream).
        $this->declareWarAfterBattle($defenderPlayer, $battleResult);

        // Send Reaper auto-collection message to each attacking fleet whose Reapers collected
        // a debris share (ACS unions: one message per participating player).
        if ($attackerCollectedDebris->sum() > 0) {
            $reaperObject = ObjectService::getShipObjectByMachineName('reaper');

            foreach ($battleResult->attackerFleetResults as $fleetResult) {
                if ($fleetResult->debrisShare->sum() <= 0) {
                    continue;
                }

                $fleetOwner = $this->playerServiceFactory->make($fleetResult->playerId);
                $fleetReaperCount = $fleetResult->unitsResult->getAmountByMachineName('reaper');
                $reaperCargoCapacity = (int)($reaperObject->properties->capacity->calculate($fleetOwner)->totalValue * $fleetReaperCount);
                $originPlanetId = FleetMission::find($fleetResult->fleetMissionId)?->planet_id_from;

                $this->messageService->sendSystemMessageToPlayer($fleetOwner, DebrisFieldHarvest::class, [
                    'from' => '[planet]' . $originPlanetId . '[/planet]',
                    'to' => '[debrisfield]' . $defenderPlanet->getPlanetCoordinates()->asString(). '[/debrisfield]',
                    'coordinates' => '[coordinates]' . $defenderPlanet->getPlanetCoordinates()->asString() . '[/coordinates]',
                    'ship_name' => $reaperObject->title,
                    'ship_amount' => $fleetReaperCount,
                    'storage_capacity' => $reaperCargoCapacity,
                    'metal' => $battleResult->debris->metal->get(),
                    'crystal' => $battleResult->debris->crystal->get(),
                    'deuterium' => $battleResult->debris->deuterium->get(),
                    'harvested_metal' => $fleetResult->debrisShare->metal->get(),
                    'harvested_crystal' => $fleetResult->debrisShare->crystal->get(),
                    'harvested_deuterium' => $fleetResult->debrisShare->deuterium->get(),
                ]);
            }
        }

        // Send Reaper auto-collection message to defender if debris was collected
        if ($defenderCollectedDebris->sum() > 0) {
            $reaperObject = ObjectService::getShipObjectByMachineName('reaper');
            $defenderReaperCount = $battleResult->defenderUnitsResult->getAmountByMachineName('reaper');
            $defenderReaperCargoCapacity = $reaperObject->properties->capacity->calculate($defenderPlayer)->totalValue * $defenderReaperCount;

            $this->messageService->sendSystemMessageToPlayer($defenderPlayer, DebrisFieldHarvest::class, [
                'from' => '[planet]' . $defenderPlanet->getPlanetId() . '[/planet]',
                'to' => '[debrisfield]' . $defenderPlanet->getPlanetCoordinates()->asString(). '[/debrisfield]',
                'coordinates' => '[coordinates]' . $defenderPlanet->getPlanetCoordinates()->asString() . '[/coordinates]',
                'ship_name' => $reaperObject->title,
                'ship_amount' => $defenderReaperCount,
                'storage_capacity' => $defenderReaperCargoCapacity,
                'metal' => $debrisAfterAttackerCollection->metal->get(),
                'crystal' => $debrisAfterAttackerCollection->crystal->get(),
                'deuterium' => $debrisAfterAttackerCollection->deuterium->get(),
                'harvested_metal' => $defenderCollectedDebris->metal->get(),
                'harvested_crystal' => $defenderCollectedDebris->crystal->get(),
                'harvested_deuterium' => $defenderCollectedDebris->deuterium->get(),
            ]);
        }

        // Mark the arrival mission as processed and create return mission
        // Single-attacker battles: use original return processing
        // Multi-attacker battles (ACS): each fleet is handled individually above
        if (count($battleResult->attackerFleetResults) === 1) {
            // Single-attacker battle - mark as processed and create return
            $mission->processed = 1;
            $mission->save();

            // Create and start the return mission (if single attacker has remaining units).
            $remainingCargoCapacity = $battleResult->attackerUnitsResult->getTotalCargoCapacity($attackerPlayer);
            $singleFleetResult = $battleResult->attackerFleetResults[0];

            // Total resources = remaining mission resources + remaining loot + collected debris (from attacker Reapers)
            $totalResources = new Resources(
                $singleFleetResult->survivingCargo->metal->get() + $singleFleetResult->lootShare->metal->get() + $attackerCollectedDebris->metal->get(),
                $singleFleetResult->survivingCargo->crystal->get() + $singleFleetResult->lootShare->crystal->get() + $attackerCollectedDebris->crystal->get(),
                $singleFleetResult->survivingCargo->deuterium->get() + $singleFleetResult->lootShare->deuterium->get() + $attackerCollectedDebris->deuterium->get(),
                0
            );

            // Defensive cap only: loot and carried cargo are already normalized before we reach
            // this point, so only edge-case rounding should ever hit this.
            if ($totalResources->sum() > $remainingCargoCapacity) {
                $totalResources = LootService::distributeLoot($totalResources, $remainingCargoCapacity);
            }

            // Calculate wreck field for General class attacker
            // General perk: wreck field from attacker's lost ships is transported back with the return mission
            $attackerWreckFieldData = null;
            $characterClassService = resolve(CharacterClassService::class);
            if ($characterClassService->isGeneral($attackerPlayer->getUser())) {
                // Calculate attacker's lost units (start - result = lost)
                $attackerUnitsLost = clone $battleResult->attackerUnitsStart;
                $attackerUnitsLost->subtractCollection($battleResult->attackerUnitsResult);
                $originPlanet = $this->planetServiceFactory->makeForPlayer($attackerPlayer, $mission->planet_id_from);

                // Calculate wreck field data if conditions are met
                $attackerWreckFieldData = $this->calculateAttackerWreckField($attackerUnitsLost, $battleResult->attackerUnitsStart, $originPlanet);
            }

            $this->startReturn($mission, $totalResources, $battleResult->attackerUnitsResult, 0, $attackerWreckFieldData);
        }
        // End of single-attacker return processing
        // Note: For multi-attacker battles, each fleet is already processed above with its own return mission
    }

    /**
     * @inheritdoc
     */
    /**
     * Fork-original diplomacy hook (best-effort design, NOT documented
     * upstream): after a resolved attack the victim may declare war on the
     * attacker — 80 % chance when the attacker won, 50 % when the attack
     * failed. ACS battles roll once per participating attacker player.
     * Victims that are in an alliance never gain a personal war state
     * (locked decision 2026-11-29); same-alliance pairs are rejected by
     * the diplomacy service.
     */
    private function declareWarAfterBattle(PlayerService $defenderPlayer, BattleResult $battleResult): void
    {
        $defenderUser = $defenderPlayer->getUser();

        // Allied victims are skipped entirely — their disputes live at the
        // alliance level, not in personal diplomacy states.
        if ($defenderUser->alliance_id !== null) {
            return;
        }

        $attackerWon = $battleResult->defenderUnitsResult->getAmount() === 0;
        $chance = $attackerWon
            ? (float) config('bots.war.diplomacy.declare_chance_win', 0.8)
            : (float) config('bots.war.diplomacy.declare_chance_loss', 0.5);

        /** @var array<int, bool> $attackerIds */
        $attackerIds = [];
        foreach ($battleResult->attackerFleetResults as $fleetResult) {
            $attackerIds[$fleetResult->playerId] = true;
        }

        $diplomacyService = resolve(DiplomacyService::class);

        foreach (array_keys($attackerIds) as $attackerId) {
            if ($attackerId === $defenderUser->id || $diplomacyService->atWar($defenderUser->id, $attackerId)) {
                continue;
            }

            if (random_int(1, 100) > (int) round($chance * 100)) {
                continue;
            }

            try {
                $state = $diplomacyService->declareWar($defenderUser->id, $attackerId);
            } catch (Exception) {
                // Protected pair (same alliance) — no personal war state.
                continue;
            }

            $attackerPlayer = $this->playerServiceFactory->make($attackerId);
            $params = [
                'declarer_name' => $defenderPlayer->getUsername(),
                'target_name' => $attackerPlayer->getUsername(),
                'war_end' => $state->war_expires_at?->format('d.m.Y H:i:s') ?? '',
            ];
            $this->messageService->sendSystemMessageToPlayer($defenderPlayer, WarDeclared::class, $params);
            $this->messageService->sendSystemMessageToPlayer($attackerPlayer, WarDeclared::class, $params);
        }
    }

    protected function processReturn(FleetMission $mission): void
    {
        // Load the target planet
        if ($mission->planet_id_to === null) {
            throw new RuntimeException('Attack return mission has no target planet.');
        }
        $target_planet = $this->planetServiceFactory->make($mission->planet_id_to, true);
        if ($target_planet === null) {
            throw new RuntimeException('Attack return mission target planet does not exist.');
        }
        $targetPlayer = $target_planet->getPlayer();
        if ($targetPlayer === null) {
            throw new RuntimeException('Attack return mission target planet has no owner.');
        }

        // Attack return trip: add back the units to the source planet. Then we're done.
        $target_planet->addUnits($this->fleetMissionService->getFleetUnits($mission));

        // Add resources to the origin planet (if any).
        $return_resources = $this->fleetMissionService->getResources($mission);
        if ($return_resources->any()) {
            $target_planet->addResources($return_resources);
        }

        // Create wreck field at origin planet if data exists (General class perk)
        // The wreck field is created from the attacker's lost ships and appears at the origin planet
        if (!empty($mission->wreck_field_data) && is_array($mission->wreck_field_data)) {
            $wreckFieldService = new WreckFieldService($targetPlayer, $this->settings);

            // Determine coordinates for wreck field
            // If returning to a moon, create wreck field at the planet's coordinates
            $wreckFieldCoordinates = $target_planet->isMoon()
                ? $target_planet->planet()->getPlanetCoordinates()
                : $target_planet->getPlanetCoordinates();

            // Create wreck field at origin planet
            $wreckFieldService->createWreckField(
                $wreckFieldCoordinates,
                $mission->wreck_field_data,
                $targetPlayer->getId()
            );
        }

        // Send message to player that the return mission has arrived.
        $this->sendFleetReturnMessage($mission, $targetPlayer);

        // Mark the return mission as processed
        $mission->processed = 1;
        $mission->save();
    }

    /**
     * Calculate the wreck field for attacker's lost ships (General class perk).
     * Similar logic to defender wreck field but for attacker's ships.
     *
     * @param UnitCollection $attackerUnitsLost Units lost by the attacker.
     * @param UnitCollection $attackerUnitsStart Starting units of the attacker.
     * @param PlanetService $originPlanet The planet whose Space Dock determines repairable wreckage.
     * @return array<array{machine_name: string, quantity: int, repair_progress: int}>|null Wreck field data with ships array, or null if conditions not met.
     */
    private function calculateAttackerWreckField(UnitCollection $attackerUnitsLost, UnitCollection $attackerUnitsStart, PlanetService $originPlanet): array|null
    {
        $spaceDockPlanet = $originPlanet->isMoon() ? $originPlanet->planet() : $originPlanet;
        $spaceDockLevel = max(1, $spaceDockPlanet->getObjectLevel('space_dock'));
        $spaceDockPlayer = $spaceDockPlanet->getPlayer();
        if ($spaceDockPlayer === null) {
            throw new RuntimeException('Space dock planet has no owner.');
        }
        $wreckFieldService = new WreckFieldService($spaceDockPlayer, $this->settings);
        $wreckFieldData = $wreckFieldService->calculateShipsForWreckField($attackerUnitsLost, $spaceDockLevel);

        // Check if wreck field conditions are met
        $totalLostValue = $attackerUnitsLost->toResources()->metal->get() +
                         $attackerUnitsLost->toResources()->crystal->get() +
                         $attackerUnitsLost->toResources()->deuterium->get();
        $totalFleetValue = $attackerUnitsStart->toResources()->metal->get() +
                          $attackerUnitsStart->toResources()->crystal->get() +
                          $attackerUnitsStart->toResources()->deuterium->get();

        if ($totalFleetValue > 0) {
            $destroyedPercentage = ($totalLostValue / $totalFleetValue) * 100;
            $minResourcesRequired = $this->settings->wreckFieldMinResourcesLoss();
            $minFleetPercentageRequired = $this->settings->wreckFieldMinFleetPercentage();

            // Only return wreck field data if conditions are met and there are ships
            if ($totalLostValue >= $minResourcesRequired
                && $destroyedPercentage >= $minFleetPercentageRequired
                && !empty($wreckFieldData)) {
                return $wreckFieldData;
            }
        }

        return null;
    }

    /**
     * Creates a battle report for the given battle result.
     *
     * @param PlayerService $attackPlayer The player who initiated the attack.
     * @param PlanetService $defenderPlanet The planet that was attacked.
     * @param BattleResult $battleResult The result of the battle.
     * @param Resources $collectedDebris Total debris collected automatically by Reaper ships (attacker + defender).
     * @param Resources $attackerCollectedDebris Debris collected by attacker's Reaper ships.
     * @param Resources $defenderCollectedDebris Debris collected by defender's Reaper ships.
     * @return int
     */
    private function createBattleReport(PlayerService $attackPlayer, PlanetService $defenderPlanet, BattleResult $battleResult, Resources $collectedDebris, Resources $attackerCollectedDebris, Resources $defenderCollectedDebris): int
    {
        $defenderPlayer = $defenderPlanet->getPlayer();
        if ($defenderPlayer === null) {
            throw new RuntimeException('Battle report defender planet has no owner.');
        }

        // Create new battle report record.
        $report = new BattleReport();
        $report->planet_galaxy = $defenderPlanet->getPlanetCoordinates()->galaxy;
        $report->planet_system = $defenderPlanet->getPlanetCoordinates()->system;
        $report->planet_position = $defenderPlanet->getPlanetCoordinates()->position;
        $report->planet_type = $defenderPlanet->getPlanetType()->value;

        $report->planet_user_id = $defenderPlayer->getId();

        $report->general = [
            'moon_existed' => $battleResult->moonExisted,
            'moon_chance' => $battleResult->moonChance,
            'moon_created' => $battleResult->moonCreated,
            'hamill_manoeuvre_triggered' => $battleResult->hamillManoeuvreTriggered,
            'tactical_retreat' => [
                'ratio' => $battleResult->tacticalRetreatRatio,
                'attacker_points' => $battleResult->tacticalRetreatAttackerPoints,
                'defender_points' => $battleResult->tacticalRetreatDefenderPoints,
                'defender_fled' => $battleResult->tacticalRetreatDefenderFled,
                'attacker_also_retreated' => $battleResult->tacticalRetreatAttackerAlsoRetreated,
                'deuterium_cost' => $battleResult->tacticalRetreatDeuteriumCost,
                'by' => $battleResult->tacticalRetreatDefenderFled
                    ? ($battleResult->tacticalRetreatAttackerAlsoRetreated ? 'both' : 'defender')
                    : 'none',
                'supremacy' => $battleResult->tacticalRetreatAttackerPoints,
            ],
        ];

        $characterClassService = app(CharacterClassService::class);
        $attackerCharacterClass = $characterClassService->getCharacterClass($attackPlayer->getUser());
        $defenderCharacterClass = $characterClassService->getCharacterClass($defenderPlayer->getUser());

        $report->attacker = [
            'player_id' => $attackPlayer->getId(),
            'resource_loss' => $battleResult->attackerResourceLoss->sum(),
            'units' => $battleResult->attackerUnitsStart->toArray(),
            'weapon_technology' => $battleResult->attackerWeaponLevel,
            'shielding_technology' => $battleResult->attackerShieldLevel,
            'armor_technology' => $battleResult->attackerArmorLevel,
            'planet_id' => $battleResult->attackerPlanetId,
            'character_class' => $attackerCharacterClass?->getName(),
        ];

        $report->defender = [
            'player_id' => $defenderPlayer->getId(),
            'resource_loss' => $battleResult->defenderResourceLoss->sum(),
            'units' => $battleResult->defenderUnitsStart->toArray(),
            'weapon_technology' => $battleResult->defenderWeaponLevel,
            'shielding_technology' => $battleResult->defenderShieldLevel,
            'armor_technology' => $battleResult->defenderArmorLevel,
            'character_class' => $defenderCharacterClass?->getName(),
        ];

        // Vanilla battle reports list every participating fleet separately ("Attacker
        // <player> [<coords>]" per fleet) for ACS battles. Store the per-fleet breakdown
        // (aggregated blocks above remain for the combined totals) so the report view
        // can split the attacker and defender sides by fleet.
        $attackerData = $report->attacker;
        $attackerData['fleets'] = $this->buildAttackerFleetsForReport($battleResult);
        $report->attacker = $attackerData;

        $defenderData = $report->defender;
        $defenderData['fleets'] = $this->buildDefenderFleetsForReport(
            $battleResult,
            $defenderPlanet->getPlanetCoordinates()->asString()
        );
        $report->defender = $defenderData;

        $report->loot = [
            'percentage' => $battleResult->lootPercentage,
            'metal' => (int)$battleResult->loot->metal->get(),
            'crystal' => (int)$battleResult->loot->crystal->get(),
            'deuterium' => (int)$battleResult->loot->deuterium->get(),
        ];

        $report->debris = [
            'metal' => $battleResult->debris->metal->get(),
            'crystal' => $battleResult->debris->crystal->get(),
            'deuterium' => $battleResult->debris->deuterium->get(),
            'collected_metal' => $collectedDebris->metal->get(),
            'collected_crystal' => $collectedDebris->crystal->get(),
            'collected_deuterium' => $collectedDebris->deuterium->get(),
            'attacker_collected_metal' => $attackerCollectedDebris->metal->get(),
            'attacker_collected_crystal' => $attackerCollectedDebris->crystal->get(),
            'attacker_collected_deuterium' => $attackerCollectedDebris->deuterium->get(),
            'defender_collected_metal' => $defenderCollectedDebris->metal->get(),
            'defender_collected_crystal' => $defenderCollectedDebris->crystal->get(),
            'defender_collected_deuterium' => $defenderCollectedDebris->deuterium->get(),
        ];

        $report->repaired_defenses = $battleResult->repairedDefenses->toArray();

        // Save defender's wreck field data (ships recoverable via Space Dock)
        if (!empty($battleResult->wreckField) && ($battleResult->wreckField['formed'] ?? false)) {
            $wreckageData = [];
            foreach ($battleResult->wreckField['ships'] as $ship) {
                $wreckageData[$ship['machine_name']] = $ship['quantity'];
            }
            $report->wreckage = $wreckageData;
        }

        // Save General class attacker's wreck field in the report.
        // Shown only if the attacker is General class AND at least one ship survived
        // (survivor condition ensures there is a return mission to transport the wreckage back).
        if ($characterClassService->isGeneral($attackPlayer->getUser())
            && $battleResult->attackerUnitsResult->getAmount() > 0) {
            $attackerUnitsLost = clone $battleResult->attackerUnitsStart;
            $attackerUnitsLost->subtractCollection($battleResult->attackerUnitsResult);
            $originPlanet = $this->planetServiceFactory->makeForPlayer($attackPlayer, $battleResult->attackerPlanetId);
            $generalWreckData = $this->calculateAttackerWreckField($attackerUnitsLost, $battleResult->attackerUnitsStart, $originPlanet);

            if ($generalWreckData !== null) {
                $generalWreckForReport = [];
                foreach ($generalWreckData as $ship) {
                    $generalWreckForReport[$ship['machine_name']] = $ship['quantity'];
                }
                $general = $report->general;
                $general['attacker_wreckage'] = $generalWreckForReport;
                $report->general = $general;
            }
        }

        $rounds = [];
        foreach ($battleResult->rounds as $round) {
            $rounds[] = [
                'attacker_ships' => $round->attackerShips->toArray(),
                'defender_ships' => $round->defenderShips->toArray(),
                'attacker_losses' => $round->attackerLosses->toArray(),
                'defender_losses' => $round->defenderLosses->toArray(),
                'attacker_losses_in_this_round' => $round->attackerLossesInRound->toArray(),
                'defender_losses_in_this_round' => $round->defenderLossesInRound->toArray(),
                'absorbed_damage_attacker' => $round->absorbedDamageAttacker,
                'absorbed_damage_defender' => $round->absorbedDamageDefender,
                'full_strength_attacker' => $round->fullStrengthAttacker,
                'full_strength_defender' => $round->fullStrengthDefender,
                'hits_attacker' => $round->hitsAttacker,
                'hits_defender' => $round->hitsDefender,
            ];
        }

        $report->rounds = $rounds;
        $report->save();

        return $report->id;
    }

    /**
     * Build the per-fleet breakdown for the attacking side of a battle report. The
     * original game lists every participating ACS fleet separately, so each entry
     * holds the owning player, the origin coordinates (snapshotted at report
     * creation time) and the fleet's unit composition and losses.
     *
     * @param BattleResult $battleResult
     * @return array<int, array<string, mixed>>
     */
    private function buildAttackerFleetsForReport(BattleResult $battleResult): array
    {
        $fleets = [];

        foreach ($battleResult->attackerFleetResults as $fleetResult) {
            $fleetMission = FleetMission::find($fleetResult->fleetMissionId);
            if ($fleetMission === null) {
                continue;
            }

            $fleets[] = [
                'player_id' => $fleetResult->playerId,
                'player_name' => $this->playerServiceFactory->make($fleetResult->playerId, true)->getUsername(false),
                'coords' => $fleetMission->galaxy_from . ':' . $fleetMission->system_from . ':' . $fleetMission->position_from,
                'units' => $fleetResult->unitsStart->toArray(),
                'lost' => $fleetResult->unitsLost->toArray(),
            ];
        }

        return $fleets;
    }

    /**
     * Build the per-fleet breakdown for the defending side of a battle report. The
     * planet owner's stationary forces have no fleet mission and keep the defended
     * planet's coordinates; ACS Defend fleets report their origin coordinates.
     *
     * @param BattleResult $battleResult
     * @param string $planetCoords
     * @return array<int, array<string, mixed>>
     */
    private function buildDefenderFleetsForReport(BattleResult $battleResult, string $planetCoords): array
    {
        $fleets = [];

        foreach ($battleResult->defenderFleetResults as $fleetResult) {
            $coords = $planetCoords;

            if ($fleetResult->fleetMissionId !== 0) {
                $fleetMission = FleetMission::find($fleetResult->fleetMissionId);
                if ($fleetMission === null) {
                    continue;
                }

                $coords = $fleetMission->galaxy_from . ':' . $fleetMission->system_from . ':' . $fleetMission->position_from;
            }

            $fleets[] = [
                'player_id' => $fleetResult->ownerId,
                'player_name' => $this->playerServiceFactory->make($fleetResult->ownerId, true)->getUsername(false),
                'coords' => $coords,
                'units' => $fleetResult->unitsStart->toArray(),
                'lost' => $fleetResult->unitsLost->toArray(),
            ];
        }

        return $fleets;
    }

    /**
     * Split the union-wide debris automatically collected by Reaper ships across the
     * attacking fleets proportionally to their surviving Reaper cargo capacity. The
     * rounding remainder goes to the fleet with the largest capacity, so the shares
     * always sum exactly to the collected amount.
     *
     * @param array<AttackerFleetResult> $fleetResults
     * @param array<int, int> $fleetReaperCapacity Fleet mission ID => surviving Reaper cargo capacity
     * @param int $totalReaperCapacity
     * @param Resources $collectedDebris
     * @return void
     */
    private function distributeDebrisByCapacity(
        array $fleetResults,
        array $fleetReaperCapacity,
        int $totalReaperCapacity,
        Resources $collectedDebris
    ): void {
        if ($totalReaperCapacity <= 0 || $collectedDebris->sum() <= 0) {
            return;
        }

        // Fleet with the largest Reaper capacity receives the rounding remainder.
        $largestFleetMissionId = 0;
        $largestCapacity = 0;
        foreach ($fleetReaperCapacity as $fleetMissionId => $capacity) {
            if ($capacity > $largestCapacity) {
                $largestCapacity = $capacity;
                $largestFleetMissionId = $fleetMissionId;
            }
        }

        $sharesByFleet = [];
        foreach ($fleetResults as $fleetResult) {
            $capacity = $fleetReaperCapacity[$fleetResult->fleetMissionId] ?? 0;
            if ($capacity <= 0) {
                continue;
            }

            $sharesByFleet[$fleetResult->fleetMissionId] = [
                'metal' => (int)floor($collectedDebris->metal->get() * $capacity / $totalReaperCapacity),
                'crystal' => (int)floor($collectedDebris->crystal->get() * $capacity / $totalReaperCapacity),
                'deuterium' => (int)floor($collectedDebris->deuterium->get() * $capacity / $totalReaperCapacity),
            ];
        }

        if (isset($sharesByFleet[$largestFleetMissionId])) {
            $sharesByFleet[$largestFleetMissionId]['metal'] +=
                $collectedDebris->metal->get() - array_sum(array_column($sharesByFleet, 'metal'));
            $sharesByFleet[$largestFleetMissionId]['crystal'] +=
                $collectedDebris->crystal->get() - array_sum(array_column($sharesByFleet, 'crystal'));
            $sharesByFleet[$largestFleetMissionId]['deuterium'] +=
                $collectedDebris->deuterium->get() - array_sum(array_column($sharesByFleet, 'deuterium'));
        }

        foreach ($fleetResults as $fleetResult) {
            $shares = $sharesByFleet[$fleetResult->fleetMissionId] ?? null;
            if ($shares === null) {
                continue;
            }

            $fleetResult->debrisShare = new Resources($shares['metal'], $shares['crystal'], $shares['deuterium'], 0);
        }
    }
}
