<?php

namespace Tests\Feature;

use OGame\Models\ChatMessage;
use OGame\Models\User;
use OGame\Services\ChatService;
use OGame\Services\DiplomacyService;
use Tests\IsolatedAccountTestCase;

/**
 * Tests for the fork-original public (universe-wide) chat channel on the
 * overview page, including the system announcements (war declarations, moon
 * creations, expedition "Best Picture Of The Universe"). Best-effort design,
 * NOT documented upstream.
 */
class PublicChatTest extends IsolatedAccountTestCase
{
    private function chatService(): ChatService
    {
        return resolve(ChatService::class);
    }

    /**
     * The overview page must render the public chat panel with its header.
     */
    public function testOverviewShowsPublicChatPanel(): void
    {
        $response = $this->get('/overview');
        $response->assertStatus(200);
        $response->assertSee('Universe chat');
        $response->assertSee('publicChatForm');

        // The chat must sit directly under the events box, above the page body.
        $html = (string) $response->getContent();
        $eventsPos = strpos($html, 'id="eventboxContent"');
        $chatPos = strpos($html, 'publicChatBox');
        $bodyPos = strpos($html, 'id="inhalt"');
        $this->assertIsInt($eventsPos);
        $this->assertIsInt($chatPos);
        $this->assertIsInt($bodyPos);
        $this->assertLessThan($chatPos, $eventsPos);
        $this->assertLessThan($bodyPos, $chatPos);
    }

    /**
     * Messages sent via the HTTP endpoint must be stored on the public channel.
     */
    public function testSendPublicMessageViaHttp(): void
    {
        $response = $this->post('/chat/public/send', ['text' => 'Hello universe!']);
        $response->assertStatus(200);
        $response->assertJson(['status' => 'OK']);

        $this->assertDatabaseHas('chat_messages', [
            'sender_id' => $this->currentUserId,
            'channel' => 'public',
            'message' => 'Hello universe!',
        ]);

        $overview = $this->get('/overview');
        $overview->assertSee('Hello universe!');
        $overview->assertSee($this->currentUsername);
    }

    /**
     * Empty messages must be rejected.
     */
    public function testEmptyMessageRejected(): void
    {
        $response = $this->post('/chat/public/send', ['text' => '   ']);
        $response->assertJson(['status' => 'TEXT_EMPTY']);
    }

    /**
     * Messages longer than 200 characters must be rejected.
     */
    public function testTooLongMessageRejected(): void
    {
        $response = $this->post('/chat/public/send', ['text' => str_repeat('a', 201)]);
        $response->assertJson(['status' => 'TEXT_TOO_LONG']);

        $this->assertDatabaseMissing('chat_messages', [
            'channel' => 'public',
            'message' => str_repeat('a', 201),
        ]);
    }

    /**
     * The spam gate must reject a second post within the minimum interval
     * and accept it again once the interval has passed.
     */
    public function testSpamGateRejectsRapidFollowUp(): void
    {
        $first = $this->post('/chat/public/send', ['text' => 'One.']);
        $first->assertJson(['status' => 'OK']);

        $second = $this->post('/chat/public/send', ['text' => 'Two too fast!']);
        $second->assertJson(['status' => 'TEXT_TOO_FAST']);

        $this->travel(4)->seconds();

        $third = $this->post('/chat/public/send', ['text' => 'Three after the cooldown.']);
        $third->assertJson(['status' => 'OK']);
    }

    /**
     * Public history endpoint must return escaped text (no script injection)
     * and flag system rows.
     */
    public function testPublicHistoryEndpointEscapesText(): void
    {
        // Scope to the rows this test creates: the live universe chat
        // accumulates committed rows that the per-test transaction cannot
        // hide (see testAlreadyAtWarDoesNotReannounce).
        $baselineId = (int)ChatMessage::max('id');

        $this->post('/chat/public/send', ['text' => '<script>alert(1)</script>']);
        $this->chatService()->postSystemAnnouncement('System speaks.');

        $response = $this->get('/chat/public/history');
        $response->assertStatus(200);
        $response->assertJson(['status' => 'OK']);

        $items = array_values(array_filter(
            $response->json('chatItems'),
            static fn (array $item): bool => (int)$item['id'] > $baselineId,
        ));
        $this->assertCount(2, $items);

        $userRow = $items[0];
        $this->assertTrue($userRow['own']);
        $this->assertFalse($userRow['system']);
        $this->assertStringNotContainsString('<script>', $userRow['text']);
        $this->assertStringContainsString('&lt;script&gt;', $userRow['text']);

        $systemRow = $items[1];
        $this->assertTrue($systemRow['system']);
        $this->assertFalse($systemRow['own']);
        $this->assertEquals('Chatterbox 3000', $systemRow['sender']);
    }

    /**
     * Declaring war must post a public-channel announcement naming both players.
     */
    public function testWarDeclarationIsAnnounced(): void
    {
        $other = User::factory()->create();

        resolve(DiplomacyService::class)->declareWar($this->currentUserId, $other->id);

        $announcement = ChatMessage::where('channel', 'public')
            ->whereNull('sender_id')
            ->latest('id')
            ->first();

        $this->assertNotNull($announcement, 'War declaration was not announced in the public chat.');
        $this->assertEquals('Chatterbox 3000', $announcement->sender_name);
        $this->assertStringContainsString($this->currentUsername, $announcement->message);
        $this->assertStringContainsString($other->username, $announcement->message);
        $this->assertStringContainsString('declared war', $announcement->message);

        // And it renders on the overview page.
        $this->get('/overview')->assertSee('declared war');
    }

    /**
     * Re-declaring an already-active war must not spam a second announcement.
     */
    public function testAlreadyAtWarDoesNotReannounce(): void
    {
        $other = User::factory()->create();

        // Scope to the rows this test creates: the live universe chat
        // accumulates committed war announcements that the per-test
        // transaction cannot hide.
        $baselineId = (int)ChatMessage::max('id');

        $diplomacyService = resolve(DiplomacyService::class);
        $diplomacyService->declareWar($this->currentUserId, $other->id);
        $diplomacyService->declareWar($this->currentUserId, $other->id);

        $count = ChatMessage::where('id', '>', $baselineId)
            ->where('channel', 'public')
            ->where('message', 'like', '%declared war%')
            ->count();

        $this->assertEquals(1, $count);
    }

    /**
     * Moon creation and Best Picture announcement helpers must create public
     * system rows (the in-game hook sites are exercised by the battle and
     * expedition test suites running with these hooks active).
     */
    public function testAnnouncementHelpersCreatePublicSystemRows(): void
    {
        $moonRow = $this->chatService()->announceMoonCreation('2:344:8', 17);
        $photoRow = $this->chatService()->announceExpeditionBestPicture('PhotoHunter');

        $this->assertNull($moonRow->sender_id);
        $this->assertEquals('public', $moonRow->channel);
        $this->assertStringContainsString('[2:344:8]', $moonRow->message);
        $this->assertStringContainsString('moon has risen', $moonRow->message);

        $this->assertEquals('public', $photoRow->channel);
        $this->assertStringContainsString('PhotoHunter', $photoRow->message);
        $this->assertStringContainsString('Best Picture Of The Universe', $photoRow->message);

        $this->get('/overview')
            ->assertSee('moon has risen')
            ->assertSee('Best Picture Of The Universe');
    }

    /**
     * Messages older than the 3-day display window must not show on the
     * overview panel or in the history endpoint.
     */
    public function testMessagesOlderThanWindowAreHidden(): void
    {
        // Scope to the rows this test creates: the live universe chat
        // accumulates committed rows that the per-test transaction cannot
        // hide (see testAlreadyAtWarDoesNotReannounce).
        $baselineId = (int)ChatMessage::max('id');

        $old = $this->chatService()->sendPublicMessage($this->currentUserId, 'Ancient chatter from four days ago.');
        $old->created_at = now()->subDays(4);
        $old->save();

        $fresh = $this->chatService()->sendPublicMessage($this->currentUserId, 'Fresh chatter inside the window.');
        $this->assertGreaterThan(0, $fresh->id);

        $overview = $this->get('/overview');
        $overview->assertSee('Fresh chatter inside the window.');
        $overview->assertDontSee('Ancient chatter from four days ago.');

        $response = $this->get('/chat/public/history');
        $items = array_values(array_filter(
            $response->json('chatItems'),
            static fn (array $item): bool => (int)$item['id'] > $baselineId,
        ));
        $this->assertCount(1, $items);
        $this->assertEquals('Fresh chatter inside the window.', $items[0]['text']);
    }

    /**
     * Each displayed message carries a timestamp (the overview panel renders
     * a time element per entry).
     */
    public function testMessagesRenderWithTimestamps(): void
    {
        $this->chatService()->sendPublicMessage($this->currentUserId, 'Timestamped chatter.');

        $this->get('/overview')->assertSee('publicChatTime', false);

        $response = $this->get('/chat/public/history');
        $items = $response->json('chatItems');
        $this->assertNotEmpty($items);
        $this->assertGreaterThan(0, $items[0]['date']);
    }

    /**
     * Public channel rows must never leak into the DM conversation list.
     */
    public function testPublicMessagesDoNotLeakIntoConversations(): void
    {
        $this->post('/chat/public/send', ['text' => 'Public chatter.']);

        $conversations = $this->chatService()->getRecentConversations($this->currentUserId);

        $this->assertSame([], $conversations);
    }
}
