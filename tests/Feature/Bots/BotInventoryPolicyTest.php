<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use LogicException;
use OGame\Bots\Brain\InventoryPolicy;
use OGame\Bots\Brain\SnapshotBuilder;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\Bot;
use OGame\Services\Auction\AuctionCatalog;
use OGame\Services\PlayerService;
use Tests\IsolatedAccountTestCase;

/**
 * Inventory policy: bots spend what they win at the auction house instead of
 * letting it pile up. Resource boosters go on the bot's planet, queue robots
 * only when the matching queue is at least as long as the robot's reduction
 * (the biggest robot that fits first), and anything without a matching queue
 * simply waits in the inventory.
 */
class BotInventoryPolicyTest extends IsolatedAccountTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['bots.inventory.enabled' => true]);
    }

    private function createBot(string $profile = 'collector'): Bot
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => $profile]));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        $personality = $bot->personality;
        $personality['habits'] = [];
        $bot->personality = $personality;
        $bot->save();

        return $bot;
    }

    private function reloadPlayer(Bot $bot): PlayerService
    {
        return resolve(PlayerServiceFactory::class)->make($bot->user_id, true);
    }

    /**
     * One heartbeat's worth of the inventory policy, run directly on a fresh
     * snapshot (the rest of the brain is not involved).
     */
    private function runPolicy(Bot $bot): int
    {
        $player = $this->reloadPlayer($bot);
        $player->update();
        foreach ($player->planets->allPlanets() as $planet) {
            $planet->update();
        }

        return resolve(InventoryPolicy::class)->conduct(
            resolve(SnapshotBuilder::class)->build($player),
            $bot->personalityObject(),
        );
    }

    private function itemKey(string $type, string $tier): string
    {
        return (string) array_key_first(array_filter(
            AuctionCatalog::items(),
            fn (array $item) => $item['type'] === $type && $item['tier'] === $tier,
        ));
    }

    private function giveItem(Bot $bot, string $key, int $quantity = 1): void
    {
        DB::table('player_items')->insert([
            'user_id' => $bot->user_id,
            'item_key' => $key,
            'item_version' => 1,
            'quantity' => $quantity,
        ]);
    }

    /**
     * The planet the inventory policy would pick for a resource booster: the
     * one whose mine for that resource produces the most. Mirrors the policy
     * so a test can assert the effect landed on the right body without
     * hard-coding which starter planet happens to roll higher. The planets
     * are updated first, exactly like a heartbeat does before the snapshot —
     * production is a stored column that only means something once recomputed.
     */
    private function bestProducer(Bot $bot, string $resource): int
    {
        $player = $this->reloadPlayer($bot);
        $player->update();
        $planets = $player->planets->allPlanets();
        foreach ($planets as $planet) {
            $planet->update();
        }

        $best = null;
        $bestRate = -1.0;
        foreach ($planets as $planet) {
            $rate = match ($resource) {
                'metal' => $planet->getMetalProductionPerSecond(),
                'crystal' => $planet->getCrystalProductionPerSecond(),
                'deuterium' => $planet->getDeuteriumProductionPerSecond(),
                default => throw new LogicException('Unknown resource: ' . $resource),
            };
            if ($rate > $bestRate) {
                $bestRate = $rate;
                $best = $planet;
            }
        }

        return $best?->getPlanetId() ?? 0;
    }

    /**
     * Seed one unprocessed queue order like the auctioneer test does: the
     * robot-facing queues carry a level target plus the building flag, unit
     * queues carry an amount plus a progress stamp.
     */
    private function queueOrder(string $table, int $planetId, int $seconds, int $objectId): int
    {
        $now = (int) now()->timestamp;
        $order = [
            'planet_id' => $planetId,
            'time_start' => $now,
            'time_end' => $now + $seconds,
            'time_duration' => $seconds,
            'object_id' => $objectId,
        ];
        $order += $table === 'unit_queues'
            ? ['object_amount' => 1, 'time_progress' => $now]
            : ['object_level_target' => 1, 'building' => 1];

        return DB::table($table)->insertGetId($order);
    }

    public function testBotActivatesAResourceBoosterOnItsBestProducingPlanet(): void
    {
        $bot = $this->createBot();

        $key = $this->itemKey('metal', 'bronze');
        $this->giveItem($bot, $key);

        // The starter planets roll different fields, so work out which one
        // the policy should target before running it.
        $bestPlanetId = $this->bestProducer($bot, 'metal');
        $this->assertNotSame(0, $bestPlanetId);

        $this->assertSame(1, $this->runPolicy($bot));

        $this->assertDatabaseHas('player_items', [
            'user_id' => $bot->user_id, 'item_key' => $key, 'quantity' => 0,
        ]);
        $this->assertDatabaseHas('planet_item_effects', [
            'planet_id' => $bestPlanetId,
            'resource_type' => 'metal',
            'item_key' => $key,
            'bonus_percent' => 10,
            'ends_at' => (int) now()->timestamp + 604800,
        ]);
        // Only the best producer got boosted — the other planet waits.
        $this->assertSame(1, DB::table('planet_item_effects')
            ->where('resource_type', 'metal')
            ->where('item_key', $key)
            ->count());
        $this->assertSame(1, DB::table('item_movements')
            ->where(['user_id' => $bot->user_id, 'item_key' => $key, 'kind' => 'use'])
            ->count());
    }

    public function testBotHoldsABoosterWhileADifferentBoosterIsRunning(): void
    {
        $bot = $this->createBot();

        // Another metal booster already runs on the planet the policy would
        // pick: the engine says a different item may not stack, so the bot
        // waits it out instead of wasting the new one elsewhere.
        $bestPlanetId = $this->bestProducer($bot, 'metal');
        $this->assertNotSame(0, $bestPlanetId);
        $activeKey = $this->itemKey('metal', 'silver');
        DB::table('planet_item_effects')->insert([
            'planet_id' => $bestPlanetId,
            'resource_type' => 'metal',
            'item_key' => $activeKey,
            'item_version' => 1,
            'bonus_percent' => 20,
            'starts_at' => (int) now()->timestamp - 60,
            'ends_at' => (int) now()->timestamp + 3600,
        ]);

        $key = $this->itemKey('metal', 'bronze');
        $this->giveItem($bot, $key);

        $this->assertSame(0, $this->runPolicy($bot));

        $this->assertDatabaseHas('player_items', [
            'user_id' => $bot->user_id, 'item_key' => $key, 'quantity' => 1,
        ]);
        $this->assertDatabaseHas('planet_item_effects', [
            'planet_id' => $bestPlanetId,
            'resource_type' => 'metal',
            'item_key' => $activeKey,
        ]);
    }

    public function testBotUsesAKrakenWhenTheBuildingQueueIsLongEnough(): void
    {
        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        $now = (int) now()->timestamp;

        $key = $this->itemKey('kraken', 'bronze');
        $this->giveItem($bot, $key);
        // A one-hour building order: long enough for the 30-minute robot.
        $order = $this->queueOrder('building_queues', $home->getPlanetId(), 3600, 1);

        $this->assertSame(1, $this->runPolicy($bot));

        $this->assertDatabaseHas('player_items', [
            'user_id' => $bot->user_id, 'item_key' => $key, 'quantity' => 0,
        ]);
        $this->assertDatabaseHas('building_queues', [
            'id' => $order,
            'time_start' => $now - 1800,
            'time_end' => $now + 1800,
        ]);
    }

    public function testBotHoldsARobotWhenTheQueueIsShorterThanItsReduction(): void
    {
        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        $now = (int) now()->timestamp;

        $key = $this->itemKey('kraken', 'bronze');
        $this->giveItem($bot, $key);
        // Only ten minutes of queue left — burning the 30-minute robot here
        // would throw 20 minutes of it away, so the bot holds.
        $order = $this->queueOrder('building_queues', $home->getPlanetId(), 600, 1);

        $this->assertSame(0, $this->runPolicy($bot));

        $this->assertDatabaseHas('player_items', [
            'user_id' => $bot->user_id, 'item_key' => $key, 'quantity' => 1,
        ]);
        $this->assertDatabaseHas('building_queues', [
            'id' => $order,
            'time_start' => $now,
            'time_end' => $now + 600,
        ]);
    }

    public function testRobotsWithoutAQueueStayInInventory(): void
    {
        $bot = $this->createBot();

        $keys = [
            $this->itemKey('kraken', 'bronze'),
            $this->itemKey('detroid', 'bronze'),
            $this->itemKey('newtron', 'bronze'),
        ];
        foreach ($keys as $key) {
            $this->giveItem($bot, $key);
        }

        // Nothing is being built, researched or produced anywhere.
        $this->assertSame(0, $this->runPolicy($bot));

        foreach ($keys as $key) {
            $this->assertDatabaseHas('player_items', [
                'user_id' => $bot->user_id, 'item_key' => $key, 'quantity' => 1,
            ]);
        }
        $this->assertSame(0, DB::table('item_movements')
            ->where(['user_id' => $bot->user_id, 'kind' => 'use'])
            ->count());
    }

    public function testBotUsesANewtronOnTheResearchQueue(): void
    {
        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        $now = (int) now()->timestamp;

        $key = $this->itemKey('newtron', 'bronze');
        $this->giveItem($bot, $key);
        $order = $this->queueOrder('research_queues', $home->getPlanetId(), 3600, 106);

        $this->assertSame(1, $this->runPolicy($bot));

        $this->assertDatabaseHas('player_items', [
            'user_id' => $bot->user_id, 'item_key' => $key, 'quantity' => 0,
        ]);
        $this->assertDatabaseHas('research_queues', [
            'id' => $order,
            'time_end' => $now + 1800,
        ]);
    }

    public function testBotUsesADetroidOnTheUnitQueue(): void
    {
        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        $now = (int) now()->timestamp;

        $key = $this->itemKey('detroid', 'bronze');
        $this->giveItem($bot, $key);
        $order = $this->queueOrder('unit_queues', $home->getPlanetId(), 3600, 401);

        $this->assertSame(1, $this->runPolicy($bot));

        $this->assertDatabaseHas('player_items', [
            'user_id' => $bot->user_id, 'item_key' => $key, 'quantity' => 0,
        ]);
        $this->assertDatabaseHas('unit_queues', [
            'id' => $order,
            'time_end' => $now + 1800,
        ]);
    }

    public function testBotSpendsTheBiggestRobotThatFitsTheQueue(): void
    {
        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        $now = (int) now()->timestamp;

        $bronze = $this->itemKey('kraken', 'bronze');
        $silver = $this->itemKey('kraken', 'silver');
        $this->giveItem($bot, $bronze);
        $this->giveItem($bot, $silver);
        // Exactly two hours of queue: the 2-hour robot fits to the second,
        // the half-hour robot would be left with nothing to shorten.
        $order = $this->queueOrder('building_queues', $home->getPlanetId(), 7200, 1);

        $this->assertSame(1, $this->runPolicy($bot));

        $this->assertDatabaseHas('player_items', [
            'user_id' => $bot->user_id, 'item_key' => $silver, 'quantity' => 0,
        ]);
        $this->assertDatabaseHas('player_items', [
            'user_id' => $bot->user_id, 'item_key' => $bronze, 'quantity' => 1,
        ]);
        $this->assertDatabaseHas('building_queues', [
            'id' => $order,
            'time_start' => $now - 7200,
            'time_end' => $now,
        ]);
    }

    public function testDisabledInventoryPolicyKeepsItemsUntouched(): void
    {
        config(['bots.inventory.enabled' => false]);

        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);

        $key = $this->itemKey('kraken', 'bronze');
        $this->giveItem($bot, $key);
        $this->queueOrder('building_queues', $home->getPlanetId(), 7200, 1);

        $this->assertSame(0, $this->runPolicy($bot));

        $this->assertDatabaseHas('player_items', [
            'user_id' => $bot->user_id, 'item_key' => $key, 'quantity' => 1,
        ]);
    }
}
