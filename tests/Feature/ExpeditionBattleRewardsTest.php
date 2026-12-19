<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use OGame\GameMissions\BattleEngine\Models\BattleResult;
use OGame\GameMissions\ExpeditionMission;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\FleetMission;
use OGame\Models\Resources;
use OGame\Services\Auction\AuctionCatalog;
use OGame\Services\ObjectService;
use ReflectionClass;
use Tests\IsolatedAccountTestCase;

/**
 * Fork-original expedition battle rewards (best-effort, NOT documented
 * upstream): winning against aliens grants a Gold-tier shop item, winning
 * against pirates captures a portion of the pirate fleet plus a random
 * resource find up to the surviving fleet's free cargo capacity, and being
 * beaten with a surviving fleet salvages a Bronze-tier item. A total loss
 * grants nothing.
 */
class ExpeditionBattleRewardsTest extends IsolatedAccountTestCase
{
    /**
     * Create a bare expedition mission row owned by the test user.
     */
    private function makeMission(float $cargoMetal = 0): FleetMission
    {
        $mission = new FleetMission();
        $mission->user_id = $this->currentUserId;
        $mission->mission_type = 15;
        $mission->metal = $cargoMetal;
        $mission->save();

        return $mission;
    }

    /**
     * Invoke the private rewards applier directly.
     *
     * @param FleetMission $mission The expedition mission.
     * @param string $npcType 'pirate' or 'alien'.
     * @param UnitCollection $npcFleet The generated enemy fleet (pre-battle).
     * @param UnitCollection $playerSurvivors The player's surviving units.
     * @param int $npcSurvivors Units the enemy fleet has left after the battle.
     * @return array{UnitCollection, Resources}
     */
    private function invokeRewards(FleetMission $mission, string $npcType, UnitCollection $npcFleet, UnitCollection $playerSurvivors, int $npcSurvivors): array
    {
        $battleResult = new BattleResult();
        $battleResult->attackerUnitsResult = $playerSurvivors;
        $battleResult->defenderUnitsResult = new UnitCollection();
        if ($npcSurvivors > 0) {
            $battleResult->defenderUnitsResult->addUnit(
                ObjectService::getUnitObjectByMachineName('battlecruiser'),
                $npcSurvivors,
            );
        }

        $expeditionMission = resolve(ExpeditionMission::class);
        $method = new ReflectionClass($expeditionMission)->getMethod('applyExpeditionBattleRewards');
        $method->setAccessible(true);

        /** @var array{0: UnitCollection, 1: Resources} $result */
        $result = $method->invoke($expeditionMission, $mission, $this->planetService->getPlayer(), $npcType, $npcFleet, $battleResult);

        return $result;
    }

    /**
     * Build a UnitCollection from machine_name => amount pairs.
     *
     * @param array<string, int> $units
     */
    private function makeFleet(array $units): UnitCollection
    {
        $fleet = new UnitCollection();
        foreach ($units as $machineName => $amount) {
            $fleet->addUnit(ObjectService::getUnitObjectByMachineName($machineName), $amount);
        }

        return $fleet;
    }

    public function testWinAgainstAliensGrantsGoldItem(): void
    {
        $mission = $this->makeMission();
        $npcFleet = $this->makeFleet(['battlecruiser' => 10]);
        $playerSurvivors = $this->makeFleet(['battlecruiser' => 10]);

        [$survivors, $loot] = $this->invokeRewards($mission, 'alien', $npcFleet, $playerSurvivors, 0);

        // No fleet capture and no resource loot against aliens.
        $this->assertSame(10, $survivors->getAmountByMachineName('battlecruiser'));
        $this->assertSame(0.0, $loot->sum());

        // Exactly one Gold-tier holding, logged as a loot movement.
        $holdings = DB::table('player_items')->where('user_id', $this->currentUserId)->get();
        $this->assertCount(1, $holdings);
        $holding = $holdings->first();
        $this->assertNotNull($holding);
        $this->assertSame(1, (int) $holding->quantity);
        $catalog = AuctionCatalog::items();
        $this->assertArrayHasKey($holding->item_key, $catalog);
        $this->assertSame('gold', $catalog[$holding->item_key]['tier']);

        $movement = DB::table('item_movements')->where('user_id', $this->currentUserId)->first();
        $this->assertNotNull($movement);
        $this->assertSame('loot', $movement->kind);
        $this->assertSame(1, (int) $movement->quantity_delta);

        // The trophy message pins variation id 2 and names the item.
        $message = DB::table('messages')
            ->where('user_id', $this->currentUserId)
            ->where('key', 'expedition_gain_item')
            ->first();
        $this->assertNotNull($message);
        $params = json_decode((string) $message->params, true);
        $this->assertSame(2, $params['message_variation_id'] ?? null);
        $this->assertSame($catalog[$holding->item_key]['tier'], 'gold');
        $this->assertSame(
            AuctionCatalog::display($holding->item_key, (int) $holding->item_version)['name'],
            $params['item'] ?? null,
        );
    }

    public function testBeatenButSurvivingGrantsBronzeItem(): void
    {
        $mission = $this->makeMission();
        $npcFleet = $this->makeFleet(['destroyer' => 20]);
        $playerSurvivors = $this->makeFleet(['battlecruiser' => 5]);

        [$survivors, $loot] = $this->invokeRewards($mission, 'alien', $npcFleet, $playerSurvivors, 10);

        $this->assertSame(5, $survivors->getAmountByMachineName('battlecruiser'));
        $this->assertSame(0.0, $loot->sum());

        $holdings = DB::table('player_items')->where('user_id', $this->currentUserId)->get();
        $this->assertCount(1, $holdings);
        $holding = $holdings->first();
        $this->assertNotNull($holding);
        $catalog = AuctionCatalog::items();
        $this->assertArrayHasKey($holding->item_key, $catalog);
        $this->assertSame('bronze', $catalog[$holding->item_key]['tier']);

        // The salvage message pins variation id 3.
        $message = DB::table('messages')
            ->where('user_id', $this->currentUserId)
            ->where('key', 'expedition_gain_item')
            ->first();
        $this->assertNotNull($message);
        $params = json_decode((string) $message->params, true);
        $this->assertSame(3, $params['message_variation_id'] ?? null);
    }

    public function testTotalLossGrantsNothing(): void
    {
        $mission = $this->makeMission();
        $npcFleet = $this->makeFleet(['destroyer' => 20]);
        $playerSurvivors = new UnitCollection();

        [$survivors, $loot] = $this->invokeRewards($mission, 'pirate', $npcFleet, $playerSurvivors, 15);

        $this->assertSame(0, $survivors->getAmount());
        $this->assertSame(0.0, $loot->sum());
        $this->assertSame(0, DB::table('player_items')->where('user_id', $this->currentUserId)->count());
        $this->assertSame(0, DB::table('item_movements')->where('user_id', $this->currentUserId)->count());
    }

    public function testWinAgainstPiratesCapturesFleetAndLootsResources(): void
    {
        $mission = $this->makeMission();
        $npcFleet = $this->makeFleet(['cruiser' => 20, 'battle_ship' => 10]);
        $playerSurvivors = $this->makeFleet(['large_cargo' => 10]);

        [$survivors, $loot] = $this->invokeRewards($mission, 'pirate', $npcFleet, $playerSurvivors, 0);

        // The returning fleet keeps the player ships and gains captured pirates.
        $this->assertSame(10, $survivors->getAmountByMachineName('large_cargo'));
        $capturedCruisers = $survivors->getAmountByMachineName('cruiser');
        $capturedBattleShips = $survivors->getAmountByMachineName('battle_ship');
        $this->assertGreaterThan(0, $capturedCruisers + $capturedBattleShips, 'A pirate win always yields captured ships');

        // Captured amounts stay within the 10-50% band per ship type
        // (the fallback guarantees at least one ship of the most numerous
        // type when every type rounds down to zero).
        $this->assertLessThanOrEqual(10, $capturedCruisers, 'Captured cruisers must not exceed 50% of 20');
        $this->assertLessThanOrEqual(5, $capturedBattleShips, 'Captured battle ships must not exceed 50% of 10');

        // Resource loot never exceeds the surviving fleet's free cargo
        // capacity (the mission carries no resources in cargo here).
        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);
        $freeCapacity = $survivors->getTotalCargoCapacity($player);
        $this->assertLessThanOrEqual($freeCapacity, $loot->sum());

        // The captured fleet is announced with a ships message.
        $shipsMessage = DB::table('messages')
            ->where('user_id', $this->currentUserId)
            ->where('key', 'expedition_gain_ships')
            ->first();
        $this->assertNotNull($shipsMessage);
    }

    public function testPirateCaptureAlwaysYieldsAtLeastOneShip(): void
    {
        $mission = $this->makeMission();

        // A single-ship pirate fleet: 10-50% of 1 rounds down to 0 for every
        // type, so the fallback must capture at least one ship.
        $npcFleet = $this->makeFleet(['light_fighter' => 1]);
        $playerSurvivors = $this->makeFleet(['small_cargo' => 5]);

        [$survivors] = $this->invokeRewards($mission, 'pirate', $npcFleet, $playerSurvivors, 0);

        $this->assertSame(1, $survivors->getAmountByMachineName('light_fighter'));
    }

    public function testResourceLootRespectsFreeCargoCapacity(): void
    {
        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);
        $mission = $this->makeMission(5000);

        // One large cargo: known cargo capacity, minus 5000 metal already in
        // the mission's cargo.
        $survivors = $this->makeFleet(['large_cargo' => 1]);
        $freeCapacity = $survivors->getTotalCargoCapacity($player) - 5000;

        $expeditionMission = resolve(ExpeditionMission::class);
        $method = new ReflectionClass($expeditionMission)->getMethod('rollPirateResourceLoot');
        $method->setAccessible(true);

        for ($i = 0; $i < 25; $i++) {
            $loot = $method->invoke($expeditionMission, $mission, $player, $survivors);
            $this->assertLessThanOrEqual($freeCapacity, $loot->sum(), 'Loot must fit in the free cargo capacity');
        }
    }
}
