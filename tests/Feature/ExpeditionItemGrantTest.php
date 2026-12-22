<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use OGame\GameMissions\ExpeditionMission;
use OGame\GameMissions\Models\ExpeditionOutcomeType;
use OGame\Models\FleetMission;
use OGame\Services\Auction\AuctionCatalog;
use OGame\Services\SettingsService;
use ReflectionClass;
use Tests\IsolatedAccountTestCase;

/**
 * The expedition items outcome grants one shop-catalog item per find,
 * rolled with the auction's tier split (70/25/5 bronze/silver/gold),
 * logged as a 'loot' movement, and named in the expedition message.
 * The outcome was doubly dead before — weight 0 and missing from the
 * outcome-to-enum mapping entirely — so these pin both the dice routing
 * and the grant.
 */
class ExpeditionItemGrantTest extends IsolatedAccountTestCase
{
    /**
     * Create a bare expedition mission row owned by the test user.
     */
    private function makeMission(): FleetMission
    {
        $mission = new FleetMission();
        $mission->user_id = $this->currentUserId;
        $mission->mission_type = 15;
        $mission->save();

        return $mission;
    }

    /**
     * Invoke the private items-outcome handler directly.
     */
    private function invokeItemOutcome(FleetMission $mission): void
    {
        $expeditionMission = resolve(ExpeditionMission::class);
        $method = new ReflectionClass($expeditionMission)->getMethod('processExpeditionGainItemOutcome');
        $method->setAccessible(true);
        $method->invoke($expeditionMission, $mission);
    }

    public function testItemOutcomeGrantsOneCatalogItem(): void
    {
        $mission = $this->makeMission();

        $this->invokeItemOutcome($mission);

        // Exactly one holding, quantity 1, and a genuine catalog entry.
        $holdings = DB::table('player_items')->where('user_id', $this->currentUserId)->get();
        $this->assertCount(1, $holdings);
        $holding = $holdings->first();
        $this->assertNotNull($holding);
        $this->assertSame(1, (int) $holding->quantity);
        $this->assertSame(1, (int) $holding->item_version);
        $this->assertArrayHasKey($holding->item_key, AuctionCatalog::items());

        // The grant is logged as a loot movement.
        $movement = DB::table('item_movements')->where('user_id', $this->currentUserId)->first();
        $this->assertNotNull($movement);
        $this->assertSame('loot', $movement->kind);
        $this->assertSame(1, (int) $movement->quantity_delta);
        $this->assertSame($holding->item_key, $movement->item_key);

        // The expedition message names the granted item.
        $message = DB::table('messages')
            ->where('user_id', $this->currentUserId)
            ->where('key', 'expedition_gain_item')
            ->first();
        $this->assertNotNull($message);
        $params = json_decode((string) $message->params, true);
        // Peaceful finds pin the message variation to 1 (see the
        // ExpeditionGainItem docblock — ids are pinned per grant source).
        $this->assertSame(1, $params['message_variation_id'] ?? null);
        $this->assertSame(
            AuctionCatalog::display($holding->item_key, (int) $holding->item_version)['name'],
            $params['item'] ?? null,
        );
    }

    public function testRepeatedGrantsAccumulate(): void
    {
        $mission = $this->makeMission();

        $this->invokeItemOutcome($mission);
        $this->invokeItemOutcome($mission);

        $this->assertSame(
            2,
            (int) DB::table('player_items')->where('user_id', $this->currentUserId)->sum('quantity'),
        );
        $this->assertSame(
            2,
            DB::table('item_movements')->where('user_id', $this->currentUserId)->count(),
        );
    }

    public function testItemsOutcomeIsReachableFromTheDice(): void
    {
        // Pin the weights so only items is enabled, proving the outcome
        // mapping routes the weighted dice to GainItems.
        $settings = resolve(SettingsService::class);
        foreach ([
            'expedition_weight_dark_matter',
            'expedition_weight_ships',
            'expedition_weight_resources',
            'expedition_weight_delay',
            'expedition_weight_speedup',
            'expedition_weight_nothing',
            'expedition_weight_black_hole',
            'expedition_weight_pirates',
            'expedition_weight_aliens',
            'expedition_weight_merchant',
        ] as $key) {
            $settings->set($key, 0);
        }
        $settings->set('expedition_weight_items', 5);

        $mission = $this->makeMission();
        $expeditionMission = resolve(ExpeditionMission::class);
        $method = new ReflectionClass($expeditionMission)->getMethod('selectRandomOutcome');
        $method->setAccessible(true);

        for ($i = 0; $i < 20; $i++) {
            $this->assertSame(
                ExpeditionOutcomeType::GainItems,
                $method->invoke($expeditionMission, $mission),
            );
        }
    }
}
