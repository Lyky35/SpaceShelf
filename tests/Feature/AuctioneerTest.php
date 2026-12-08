<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OGame\Services\Auction\AuctionCatalog;
use OGame\Services\Auction\AuctionInventory;
use OGame\Services\Auction\AuctionService;
use stdClass;
use Tests\IsolatedAccountTestCase;

class AuctioneerTest extends IsolatedAccountTestCase
{
    private function openRound(): stdClass
    {
        $start = now('Asia/Shanghai')->setTime(10, 0);
        $this->travelTo($start);
        app(AuctionService::class)->tick();
        $round = DB::table('auction_rounds')->where(['slot_date' => $start->toDateString(), 'slot_hour' => 10])->first();
        if ($round === null) {
            $this->fail('Auction round was not created.');
        }

        return $round;
    }

    public function testEveryHourOpensARoundAndMidnightStartsANewGmtPlusEightDay(): void
    {
        $service = app(AuctionService::class);
        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);
        $first = Date::parse('2025-05-31 16:00:00', 'UTC');
        $this->travelTo($first->copy()->subSecond());
        $service->tick();
        $state = $service->state($player);
        $this->assertNull($state['round']);
        $this->assertSame($first->timestamp, $state['next']);
        $this->assertSame('GMT+08:00', $state['timezone_label']);
        for ($i = 0; $i < 24; $i++) {
            $this->travelTo($first->copy()->addHours($i));
            $service->tick();
            $this->assertDatabaseHas('auction_rounds', [
                'slot_date' => '2025-06-01', 'slot_hour' => $i, 'starts_at' => (int) $first->timestamp + 3600 * $i,
            ]);
            $this->assertSame('open', $service->state($player)['phase']);
        }
        $tomorrow = $first->copy()->addDay();
        $this->travelTo($first->copy()->addHours(23)->addMinutes(46));
        $service->tick();
        $this->assertSame($tomorrow->timestamp, $service->state($player)['next']);
        $this->assertSame(24, DB::table('auction_rounds')->where('slot_date', '2025-06-01')->count());

        $this->travelTo($tomorrow);
        $state = $service->state($player);
        $this->assertNull($state['round']);
        $this->assertSame($tomorrow->timestamp, $state['next']);
        $service->tick();
        $this->assertDatabaseHas('auction_rounds', [
            'slot_date' => '2025-06-02', 'slot_hour' => 0, 'starts_at' => $tomorrow->timestamp,
        ]);
        $this->assertSame('open', $service->state($player)['phase']);
    }

    private function bidData(int $amount): array
    {
        return ['request_id' => (string) Str::uuid(), 'expected_seq' => 0, 'sources' => [[
            'planet_id' => $this->currentPlanetId, 'metal' => (string) $amount, 'crystal' => '0', 'deuterium' => '0',
        ]]];
    }

    public function testRoundAndCatalogueAreSharedAndClosingTimeIsPrivate(): void
    {
        $round = $this->openRound();
        app(AuctionService::class)->tick();
        $this->assertSame(1, DB::table('auction_rounds')->where('starts_at', $round->starts_at)->count());
        $this->assertCount(18, AuctionCatalog::items());
        $base = AuctionCatalog::BASE[$round->tier];
        $this->assertGreaterThanOrEqual($base * 0.8, $round->opening_points);
        $this->assertLessThanOrEqual($base * 1.2, $round->opening_points);
        $this->assertGreaterThanOrEqual(2100, $round->ends_at - $round->starts_at);
        $this->assertLessThanOrEqual(2700, $round->ends_at - $round->starts_at);
        $this->get('/merchant')->assertOk()->assertSee(route('auction.index'));
        $this->get(route('auction.index'))->assertOk()->assertSeeHtml('au-bid');
        $state = $this->getJson(route('auction.state'))->assertOk()->json();
        $this->assertSame((string) $round->opening_points, $state['round']['minimum']);
        $this->assertArrayNotHasKey('ends_at', $state['round']);
    }

    public function testBidRetryAndSettlementProduceOneDebitAndOneAward(): void
    {
        $round = $this->openRound();
        $service = app(AuctionService::class);
        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);
        DB::table('planets')->where('id', $this->currentPlanetId)->update(['metal' => 500000, 'time_last_update' => now()->timestamp]);
        $data = $this->bidData($round->opening_points);
        $first = $service->bid($player, $round->id, $data);
        $this->assertEquals($first, $service->bid($player, $round->id, $data));
        $this->assertEquals(500000 - $round->opening_points, DB::table('planets')->where('id', $this->currentPlanetId)->value('metal'));
        $this->travelTo(now()->setTimestamp($round->ends_at));
        $service->tick();
        $service->tick();
        $this->assertEquals($first, $service->bid($player, $round->id, $data));
        $this->assertDatabaseHas('auction_rounds', ['id' => $round->id, 'status' => 'sold', 'bid_count' => 1]);
        $this->assertDatabaseHas('player_items', ['user_id' => $this->currentUserId, 'item_key' => $round->item_key, 'quantity' => 1]);
        $this->assertSame(1, DB::table('item_movements')->where('round_id', $round->id)->count());
        $this->assertSame(1, DB::table('messages')->where(['user_id' => $this->currentUserId, 'key' => 'auction_notice'])->count());
    }

    public function testSecondSourceFailureRollsBackFirstDebit(): void
    {
        $round = $this->openRound();
        $other = $this->createForeignPlanet();
        DB::table('planets')->where('id', $this->currentPlanetId)->update(['metal' => 500000, 'time_last_update' => now()->timestamp]);
        $data = $this->bidData($round->opening_points);
        $data['sources'][] = ['planet_id' => $other->getPlanetId(), 'metal' => '1', 'crystal' => '0', 'deuterium' => '0'];
        $this->withHeader('X-CSRF-TOKEN', (string) csrf_token())->postJson(route('auction.bid', $round->id), $data)->assertForbidden();
        $this->assertDatabaseHas('planets', ['id' => $this->currentPlanetId, 'metal' => 500000]);
        $this->assertDatabaseHas('auction_rounds', ['id' => $round->id, 'highest_points' => 0, 'bid_count' => 0]);
        $this->assertDatabaseMissing('auction_bids', ['request_id' => $data['request_id']]);
    }

    public function testFirstBidThresholdAndForbiddenCurrency(): void
    {
        $round = $this->openRound();
        $data = $this->bidData($round->opening_points - 1);
        $url = route('auction.bid', $round->id);
        $this->withHeader('X-CSRF-TOKEN', (string) csrf_token())->postJson($url, $data)->assertUnprocessable();
        $data['sources'][0]['honor'] = 10000;
        $this->postJson($url, $data)->assertUnprocessable();
        $this->assertDatabaseMissing('auction_bids', ['round_id' => $round->id]);
    }

    public function testBoosterReceiptAndRenewalApplyExactlyOnce(): void
    {
        $inventory = app(AuctionInventory::class);
        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);
        $key = array_key_first(array_filter(AuctionCatalog::items(), fn ($v) => $v['type'] === 'metal' && $v['tier'] === 'silver'));
        $item = ['user_id' => $player->getId(), 'item_key' => $key, 'item_version' => 1];
        DB::table('player_items')->insert($item + ['quantity' => 2]);
        $data = ['request_id' => (string) Str::uuid(), 'item_key' => $key, 'item_version' => 1,
            'planet_id' => $this->currentPlanetId, 'token' => '0'];
        $first = $inventory->consume($player, $data);
        $this->assertSame($first, $inventory->consume($player, $data));
        $this->assertSame((int) now()->timestamp + 604800, $first['ends_at']);
        $data['token'] = (string) $first['ends_at'];
        $data['request_id'] = (string) Str::uuid();
        $second = $inventory->consume($player, $data);
        $this->assertSame((int) now()->timestamp + 2 * 604800, $second['ends_at']);
        $this->assertDatabaseHas('player_items', $item + ['quantity' => 0]);
        $this->planetService->reloadPlanet();
        $this->assertSame(20, $this->planetService->itemProductionPercent('metal'));
    }

    public function testOfflineProductionStopsBoostingAtExpiry(): void
    {
        $now = (int) now()->timestamp;
        $key = array_key_first(array_filter(AuctionCatalog::items(), fn ($v) => $v['type'] === 'metal' && $v['tier'] === 'silver'));
        $stock = ['item_key' => $key, 'item_version' => 1];
        DB::table('planets')->where('id', $this->currentPlanetId)->update([
            'metal' => 0, 'metal_mine' => 3, 'solar_plant' => 10, 'has_item_effects' => true, 'time_last_update' => $now,
        ]);
        DB::table('planet_item_effects')->insert($stock + ['planet_id' => $this->currentPlanetId,
            'resource_type' => 'metal', 'bonus_percent' => 20, 'starts_at' => $now, 'ends_at' => $now + 3600]);
        $body = $this->planetService;
        $body->reloadPlanet();
        $body->updateResourceProductionStats();
        $boosted = $body->getMetalProductionPerHour();
        $this->travelTo(now()->addHours(2));
        $body->updateResources();
        $ordinary = $body->getMetalProductionPerHour();
        $this->assertLessThan($boosted, $ordinary);
        $this->assertEqualsWithDelta($boosted + $ordinary, $body->metal()->get(), 0.001);
    }

    public function testRobotsKeepEmptyStockAndShortenTheSelectedQueue(): void
    {
        $inventory = app(AuctionInventory::class);
        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);
        $secondPlanet = $this->secondPlanetService;
        $this->assertNotNull($secondPlanet);
        foreach (['kraken' => 'building_queues', 'newtron' => 'research_queues', 'detroid' => 'unit_queues'] as $type => $table) {
            $key = (string) array_key_first(array_filter(AuctionCatalog::items(), fn ($v) => $v['type'] === $type && $v['tier'] === 'bronze'));
            $stock = ['user_id' => $this->currentUserId, 'item_key' => $key, 'item_version' => 1];
            DB::table('player_items')->insert($stock + ['quantity' => 1]);
            $pid = $type === 'newtron' ? 0 : $this->currentPlanetId;
            $this->assertFalse($inventory->preview($player->getId(), $key, 1, $pid)['usable']);
            $now = (int) now()->timestamp;
            $queue = ['planet_id' => $type === 'newtron' ? $secondPlanet->getPlanetId() : $pid,
                'time_start' => $now, 'time_end' => $now + 600, 'time_duration' => 600,
                'object_id' => ['kraken' => 1, 'newtron' => 106, 'detroid' => 401][$type]];
            $queue += $type === 'detroid' ? ['object_amount' => 1, 'time_progress' => $now]
                : ['object_level_target' => 1, 'building' => 1];
            $order = DB::table($table)->insertGetId($queue);
            $preview = $inventory->preview($player->getId(), $key, 1, $pid);
            $result = $inventory->consume($player, ['item_key' => $key, 'item_version' => 1, 'planet_id' => $pid,
                'request_id' => (string) Str::uuid(), 'token' => $preview['token']]);
            $this->assertSame(600, $result['seconds']);
            $this->assertDatabaseHas($table, ['id' => $order, 'time_end' => $now]);
            $this->assertDatabaseHas('player_items', $stock + ['quantity' => 0]);
        }
    }

    public function testBiddersOnlyTopUpAndTheOutbidCommanderReceivesOneNotice(): void
    {
        $other = $this->createForeignPlanet();
        $otherPlayer = $other->getPlayer();
        $this->assertNotNull($otherPlayer);
        $round = $this->openRound();
        DB::table('auction_rounds')->where('id', $round->id)->update(['opening_points' => 5400]);
        DB::table('users')->where('id', $this->currentUserId)->update(['commander_expires_at' => now()->addDay(), 'auctioneer_notifications' => true]);
        DB::table('planets')->whereIn('id', [$this->currentPlanetId, $other->getPlanetId()])
            ->update(['metal' => 20000, 'crystal' => 20000, 'deuterium' => 20000, 'time_last_update' => now()->timestamp]);
        $auction = app(AuctionService::class);
        $player = $this->planetService->getPlayer();
        $this->assertNotNull($player);
        $auction->bid($player, $round->id, $this->bidData(5400));
        $rival = $this->bidData(400);
        $rival['expected_seq'] = 1;
        $rival['sources'][0]['planet_id'] = $other->getPlanetId();
        $rival['sources'][0]['crystal'] = '4000';
        $auction->bid($otherPlayer, $round->id, $rival);
        $auction->bid($otherPlayer, $round->id, $rival);
        $this->assertSame(1, DB::table('messages')->where(['key' => 'auction_notice', 'user_id' => $player->getId()])->count());
        $again = $this->bidData(500);
        $again['sources'][0]['deuterium'] = '500';
        $again['expected_seq'] = 2;
        $receipt = $auction->bid($player, $round->id, $again);
        $this->assertNotNull($receipt);
        $this->assertSame('7400', $receipt['total']);
        $this->assertSame('2000', $receipt['delta']);
        $this->travelTo(now()->setTimestamp($round->ends_at));
        $auction->tick();
        $this->assertDatabaseHas('planets', ['id' => $other->getPlanetId(), 'metal' => 19600, 'crystal' => 16000]);
        $this->assertDatabaseHas('item_movements', ['user_id' => $player->getId(), 'round_id' => $round->id, 'quantity_delta' => 1]);
    }
}
