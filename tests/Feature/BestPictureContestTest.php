<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use OGame\GameMissions\ExpeditionMission;
use OGame\Models\ChatMessage;
use OGame\Models\FleetMission;
use OGame\Models\User;
use OGame\Services\Auction\AuctionCatalog;
use ReflectionClass;
use Tests\IsolatedAccountTestCase;

/**
 * The expedition super-nova photo (ExpeditionFailed variation 9, the "Best
 * Picture Of The Universe" entry) feeds a daily contest: every photo records
 * an entry, and the spaceshelf:scheduler:award-best-picture-winner draw
 * consumes one undrawn entry per run, grants a random catalog item and
 * announces the winner in the public chat. Fork-original, best-effort, NOT
 * documented upstream.
 */
class BestPictureContestTest extends IsolatedAccountTestCase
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
     * Invoke the private photo-entry recorder directly (the hook site in
     * processExpeditionFailedOutcome only fires when variation 9 rolls).
     */
    private function invokeRecordEntry(FleetMission $mission): void
    {
        $expeditionMission = resolve(ExpeditionMission::class);
        $method = new ReflectionClass($expeditionMission)->getMethod('recordBestPictureEntry');
        $method->setAccessible(true);
        $method->invoke($expeditionMission, $mission);
    }

    /**
     * Quarantine pre-existing live contest entries by marking them drawn for
     * the duration of the test transaction (the rollback restores them), so
     * the draw under test only ever sees the entries this test inserted.
     * The live universe keeps rolling expeditions, so undrawn entries can
     * appear at any time.
     */
    private function quarantineExistingEntries(): void
    {
        DB::table('expedition_best_picture_entries')
            ->whereNull('drawn_at')
            ->update(['drawn_at' => now()]);
    }

    /**
     * A rolled super-nova photo records an undrawn contest entry for the
     * mission owner.
     */
    public function testPhotoEntryIsRecordedForContest(): void
    {
        $this->invokeRecordEntry($this->makeMission());

        $entry = DB::table('expedition_best_picture_entries')
            ->where('user_id', $this->currentUserId)
            ->first();
        $this->assertNotNull($entry, 'Super-nova photo did not record a contest entry.');
        $this->assertNull($entry->drawn_at);
    }

    /**
     * The daily draw consumes one entry, grants a random catalog item (logged
     * as a 'contest' movement, named by the variation-4 message) and
     * announces the winner in the public chat.
     */
    public function testDrawGrantsPrizeItemAndAnnouncesWinner(): void
    {
        // Scope the chat assertions to rows this test creates: the live
        // universe chat accumulates committed announcements that the
        // test transaction cannot hide.
        $baselineId = (int)ChatMessage::max('id');

        $this->quarantineExistingEntries();

        DB::table('expedition_best_picture_entries')->insert([
            'user_id' => $this->currentUserId,
            'captured_at' => now(),
        ]);

        // @phpstan-ignore-next-line
        $this->artisan('spaceshelf:scheduler:award-best-picture-winner')->assertExitCode(0);

        // The entry is consumed.
        $entry = DB::table('expedition_best_picture_entries')
            ->where('user_id', $this->currentUserId)
            ->first();
        $this->assertNotNull($entry);
        $this->assertNotNull($entry->drawn_at);

        // Exactly one catalog item, granted as a contest movement.
        $holdings = DB::table('player_items')->where('user_id', $this->currentUserId)->get();
        $this->assertCount(1, $holdings);
        $holding = $holdings->first();
        $this->assertNotNull($holding);
        $this->assertSame(1, (int)$holding->quantity);
        $this->assertArrayHasKey($holding->item_key, AuctionCatalog::items());
        $movement = DB::table('item_movements')->where('user_id', $this->currentUserId)->first();
        $this->assertNotNull($movement);
        $this->assertSame('contest', $movement->kind);
        $this->assertSame(1, (int)$movement->quantity_delta);

        // The prize message pins variation 4 and names the granted item.
        $message = DB::table('messages')
            ->where('user_id', $this->currentUserId)
            ->where('key', 'expedition_gain_item')
            ->first();
        $this->assertNotNull($message);
        $params = json_decode((string)$message->params, true);
        $this->assertSame(4, $params['message_variation_id'] ?? null);
        $itemName = AuctionCatalog::display($holding->item_key, (int)$holding->item_version)['name'];
        $this->assertSame($itemName, $params['item'] ?? null);

        // The public chat announces the winner and the prize.
        $announcement = ChatMessage::where('id', '>', $baselineId)
            ->where('channel', 'public')
            ->whereNull('sender_id')
            ->latest('id')
            ->first();
        $this->assertNotNull($announcement, 'Contest winner was not announced in the public chat.');
        $this->assertStringContainsString($this->currentUsername, $announcement->message);
        $this->assertStringContainsString('Best Picture Of The Universe', $announcement->message);
        $this->assertStringContainsString((string)$itemName, $announcement->message);
    }

    /**
     * A draw without any photo entries is a silent no-op.
     */
    public function testDrawWithoutEntriesIsSilent(): void
    {
        $baselineId = (int)ChatMessage::max('id');

        // Leaves the pool empty: any live entries are quarantined for the
        // transaction, so the draw has nothing to consume.
        $this->quarantineExistingEntries();

        // @phpstan-ignore-next-line
        $this->artisan('spaceshelf:scheduler:award-best-picture-winner')->assertExitCode(0);

        $this->assertSame(0, DB::table('item_movements')->where('user_id', $this->currentUserId)->count());
        $this->assertSame(0, ChatMessage::where('id', '>', $baselineId)
            ->where('channel', 'public')
            ->whereNull('sender_id')
            ->count());
    }

    /**
     * Drawn entries never pay out twice.
     */
    public function testDrawnEntriesAreNotRedrawn(): void
    {
        $baselineId = (int)ChatMessage::max('id');

        $this->quarantineExistingEntries();

        DB::table('expedition_best_picture_entries')->insert([
            'user_id' => $this->currentUserId,
            'captured_at' => now(),
        ]);

        // @phpstan-ignore-next-line
        $this->artisan('spaceshelf:scheduler:award-best-picture-winner')->assertExitCode(0);
        // @phpstan-ignore-next-line
        $this->artisan('spaceshelf:scheduler:award-best-picture-winner')->assertExitCode(0);

        $this->assertSame(
            1,
            DB::table('item_movements')->where('user_id', $this->currentUserId)->where('kind', 'contest')->count(),
        );
        $this->assertSame(1, ChatMessage::where('id', '>', $baselineId)
            ->where('channel', 'public')
            ->whereNull('sender_id')
            ->count());
    }

    /**
     * Each daily run draws exactly one entry, even with multiple candidates
     * waiting.
     */
    public function testEachRunDrawsExactlyOneEntry(): void
    {
        $other = User::factory()->create();

        $this->quarantineExistingEntries();

        foreach ([$this->currentUserId, $other->id] as $userId) {
            DB::table('expedition_best_picture_entries')->insert([
                'user_id' => $userId,
                'captured_at' => now(),
            ]);
        }

        // @phpstan-ignore-next-line
        $this->artisan('spaceshelf:scheduler:award-best-picture-winner')->assertExitCode(0);
        $this->assertSame(1, (int)DB::table('expedition_best_picture_entries')
            ->whereIn('user_id', [$this->currentUserId, $other->id])
            ->whereNotNull('drawn_at')
            ->count());

        // @phpstan-ignore-next-line
        $this->artisan('spaceshelf:scheduler:award-best-picture-winner')->assertExitCode(0);
        $this->assertSame(2, (int)DB::table('expedition_best_picture_entries')
            ->whereIn('user_id', [$this->currentUserId, $other->id])
            ->whereNotNull('drawn_at')
            ->count());
    }
}
