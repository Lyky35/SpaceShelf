<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OGame\Bots\Brain\BotBrain;
use OGame\Bots\Brain\SnapshotBuilder;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\Bot;
use OGame\Models\Resources;
use OGame\Models\User;
use OGame\Services\Auction\AuctionCatalog;
use OGame\Services\PlayerService;
use Tests\IsolatedAccountTestCase;

/**
 * Auction house policy: bots are casual bidders. One stable interest roll per
 * item decides whether an account shows up at all, a showing account always
 * bids the smallest amount that would take the lead, no bid ever commits more
 * than the configured slice of the combined stockpile, and no account buys
 * more than once per calendar day. Baseline dice are pinned off in setUp
 * (participation_chance 0); each bidding test opts the die back in, so the
 * interest roll never decides a test by accident.
 */
class BotAuctionPolicyTest extends IsolatedAccountTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            // Dice off by default: the bot only bids when a test opts in.
            'bots.auctioneer.participation_chance' => 0.0,
            'bots.auctioneer.resource_cap' => 0.25,
            // The daily cap stays pinned at the shipped default.
            'bots.auctioneer.max_bids_per_day' => 1,
        ]);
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

    private function playOnce(Bot $bot): int
    {
        $player = $this->reloadPlayer($bot);

        $player->update();
        foreach ($player->planets->allPlanets() as $planet) {
            $planet->update();
        }

        return resolve(BotBrain::class)->play(
            resolve(SnapshotBuilder::class)->build($player),
            $bot->personalityObject(),
        );
    }

    /**
     * Open a universe-wide auction round live right now, bronze tier, so the
     * policy's open-round query finds it during the heartbeat.
     */
    private function openRound(int $openingPoints = 5000, int $minIncrement = 1000): int
    {
        $now = (int) now()->timestamp;

        return DB::table('auction_rounds')->insertGetId([
            'slot_date' => now()->toDateString(),
            'slot_hour' => (int) now()->hour,
            'starts_at' => $now - 60,
            'ends_at' => $now + 3600,
            'status' => 'open',
            'item_key' => (string) array_key_first(AuctionCatalog::items()),
            'item_version' => 1,
            'tier' => 'bronze',
            'opening_points' => $openingPoints,
            'min_increment' => $minIncrement,
            'highest_points' => 0,
            'bid_count' => 0,
        ]);
    }

    private function bidCount(int $roundId, int $uid): int
    {
        return DB::table('auction_bids')->where(['round_id' => $roundId, 'user_id' => $uid])->count();
    }

    public function testBotBidsTheMinimumOpeningPriceWhenItWantsTheItem(): void
    {
        config(['bots.auctioneer.participation_chance' => 1.0]);

        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        $home->addResources(new Resources(100000, 0, 0, 0));

        $roundId = $this->openRound(5000);

        $this->playOnce($bot);

        $this->assertSame(
            1,
            $this->bidCount($roundId, $bot->user_id),
            'A bot that wants the item bids once.',
        );
        $this->assertDatabaseHas('auction_rounds', [
            'id' => $roundId,
            'highest_points' => 5000,
            'bid_count' => 1,
        ]);

        // The bid is exactly the opening price, paid in metal from the home.
        $bid = DB::table('auction_bids')
            ->where(['round_id' => $roundId, 'user_id' => $bot->user_id])
            ->first();
        $this->assertNotNull($bid);
        $this->assertSame(5000, (int) $bid->delta_points);
        $this->assertSame(5000, (int) $bid->personal_total_after);

        $source = DB::table('auction_bid_sources')->where('bid_id', $bid->id)->first();
        $this->assertNotNull($source);
        $this->assertSame($home->getPlanetId(), (int) $source->source_planet_id);
        $this->assertSame(5000, (int) $source->metal);
        $this->assertSame(0, (int) $source->crystal);
        $this->assertSame(0, (int) $source->deuterium);
    }

    public function testBotDoesNotBidWhenItDoesNotWantTheItem(): void
    {
        // setUp pins participation_chance to 0 — the die never falls our way.
        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        $home->addResources(new Resources(100000, 0, 0, 0));

        $roundId = $this->openRound(5000);

        $this->playOnce($bot);

        $this->assertSame(0, $this->bidCount($roundId, $bot->user_id));
        $this->assertDatabaseHas('auction_rounds', ['id' => $roundId, 'bid_count' => 0]);
    }

    public function testBotSkipsWhenTheBidWouldBreakTheBudgetCap(): void
    {
        config(['bots.auctioneer.participation_chance' => 1.0]);

        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        // A modest stockpile: 25% of it cannot cover a 200k-point opening bid.
        $home->addResources(new Resources(100000, 0, 0, 0));

        $roundId = $this->openRound(200000);

        $this->playOnce($bot);

        $this->assertSame(
            0,
            $this->bidCount($roundId, $bot->user_id),
            'The bid would spend far more than the 25% cap, so the bot stays home.',
        );
        $this->assertDatabaseHas('auction_rounds', ['id' => $roundId, 'bid_count' => 0]);
    }

    public function testBotDoesNotOutbidItself(): void
    {
        config(['bots.auctioneer.participation_chance' => 1.0]);

        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        $home->addResources(new Resources(100000, 0, 0, 0));

        $roundId = $this->openRound(5000);

        $this->playOnce($bot);
        $this->playOnce($bot);

        $this->assertSame(
            1,
            $this->bidCount($roundId, $bot->user_id),
            'Already the high bidder, the bot does not climb against itself.',
        );
        $this->assertDatabaseHas('auction_rounds', ['id' => $roundId, 'bid_count' => 1]);
    }

    public function testBotRebidsTheMinimumIncrementWhenOutbid(): void
    {
        config(['bots.auctioneer.participation_chance' => 1.0]);

        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        $home->addResources(new Resources(100000, 0, 0, 0));

        $roundId = $this->openRound(5000);

        // A rival takes the lead at the opening price before the bot looks up.
        $rival = User::factory()->create();
        DB::table('auction_bids')->insert([
            'round_id' => $roundId,
            'seq' => 1,
            'user_id' => $rival->id,
            'request_id' => (string) Str::uuid(),
            'payload_hash' => str_repeat('a', 64),
            'delta_points' => 5000,
            'personal_total_after' => 5000,
            'accepted_at' => (int) now()->timestamp,
        ]);
        DB::table('auction_rounds')->where('id', $roundId)
            ->update(['highest_points' => 5000, 'bid_count' => 1]);

        $this->playOnce($bot);

        $this->assertSame(1, $this->bidCount($roundId, $bot->user_id));
        $this->assertDatabaseHas('auction_rounds', [
            'id' => $roundId,
            'highest_points' => 6000,
            'bid_count' => 2,
        ]);

        // The minimum that takes the lead back: 5000 + one 1000-point increment.
        $bid = DB::table('auction_bids')
            ->where(['round_id' => $roundId, 'user_id' => $bot->user_id])
            ->first();
        $this->assertNotNull($bid);
        $this->assertSame(6000, (int) $bid->delta_points);
        $this->assertSame(6000, (int) $bid->personal_total_after);
    }

    public function testBotPlacesAtMostOneBidPerDay(): void
    {
        config(['bots.auctioneer.participation_chance' => 1.0]);

        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $home = $player->planets->first();
        $this->assertNotNull($home);
        $home->addResources(new Resources(100000, 0, 0, 0));

        $roundId = $this->openRound(5000);

        // First visit of the day: the bot buys the item at the opening price.
        $this->playOnce($bot);
        $this->assertSame(1, $this->bidCount($roundId, $bot->user_id));

        // A rival takes the lead, so the bot would happily climb again —
        // except it already bought once today.
        $rival = User::factory()->create();
        DB::table('auction_bids')->insert([
            'round_id' => $roundId,
            'seq' => 2,
            'user_id' => $rival->id,
            'request_id' => (string) Str::uuid(),
            'payload_hash' => str_repeat('b', 64),
            'delta_points' => 1000,
            'personal_total_after' => 6000,
            'accepted_at' => (int) now()->timestamp,
        ]);
        DB::table('auction_rounds')->where('id', $roundId)
            ->update(['highest_points' => 6000, 'bid_count' => 2]);

        $this->playOnce($bot);

        $this->assertSame(
            1,
            $this->bidCount($roundId, $bot->user_id),
            'The daily cap holds: one purchase per calendar day, however tempting the next round is.',
        );
        $this->assertDatabaseHas('auction_rounds', ['id' => $roundId, 'highest_points' => 6000, 'bid_count' => 2]);
    }
}
